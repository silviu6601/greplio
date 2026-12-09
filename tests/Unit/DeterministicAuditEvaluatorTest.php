<?php

namespace Tests\Unit;

use App\Constants\EvidenceState;
use App\Services\ProfileAudit\DeterministicAuditEvaluator;
use App\Services\ProfileAudit\DeterministicAuditRuleRegistry;
use App\Services\ProfileAudit\DeterministicRuleOverrides;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeterministicAuditEvaluatorTest extends TestCase
{
    private DeterministicAuditEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake('local');
        $this->evaluator = app(DeterministicAuditEvaluator::class);
    }

    public function test_explicit_zero_photos_triggers_zero_but_not_limited(): void
    {
        $findings = $this->evaluate(['profile.total_photos' => $this->item(0, EvidenceState::EXPLICIT_ZERO, 'complete')]);

        $this->assertSame('triggered', $this->byRule($findings, 'public_photo_count_zero')['result']);
        $this->assertArrayNotHasKey('result', $this->byRule($findings, 'public_photo_count_limited'));
    }

    public function test_unknown_photo_count_is_insufficient_evidence(): void
    {
        $findings = $this->evaluate(['profile.total_photos' => $this->item(null, EvidenceState::UNKNOWN, 'unknown')]);

        $this->assertSame('insufficient_evidence', $this->byRule($findings, 'public_photo_count_zero')['result']);
    }

    public function test_failed_photo_retrieval_never_triggers_missing_content(): void
    {
        $findings = $this->evaluate(['profile.total_photos' => $this->item([], EvidenceState::RETRIEVAL_FAILED, 'unknown')]);

        $this->assertSame('insufficient_evidence', $this->byRule($findings, 'public_photo_count_zero')['result']);
    }

    public function test_null_description_is_confirmed_empty_and_triggers(): void
    {
        $findings = $this->evaluate(['profile.description' => $this->item(null, EvidenceState::CONFIRMED_EMPTY, 'complete')]);

        $this->assertSame('triggered', $this->byRule($findings, 'public_description_missing')['result']);
    }

    public function test_empty_services_triggers_but_missing_services_does_not(): void
    {
        $empty = $this->evaluate(
            ['authorized.service_items' => $this->item([], EvidenceState::CONFIRMED_EMPTY, 'complete')],
            ['has_services' => true],
        );
        $this->assertSame('triggered', $this->byRule($empty, 'authorized_services_explicit_empty')['result']);

        $missing = $this->evaluate(
            ['authorized.service_items' => $this->item(null, EvidenceState::UNKNOWN, 'unknown')],
            ['has_services' => true],
        );
        $this->assertSame('insufficient_evidence', $this->byRule($missing, 'authorized_services_explicit_empty')['result']);
    }

    public function test_posts_freshness_and_absence_are_separate(): void
    {
        $none = $this->evaluate(['posts' => $this->item([], EvidenceState::CONFIRMED_EMPTY, 'complete')]);
        $this->assertSame('triggered', $this->byRule($none, 'posts_none_returned')['result']);
        $this->assertSame('not_applicable', $this->byRule($none, 'posts_latest_older_than_threshold')['result']);

        $old = $this->evaluate(['posts' => $this->item([
            ['post_text' => 'Welcome', 'observed_at' => '2020-10-29T00:00:00+00:00'],
        ], EvidenceState::OBSERVED, 'partial')]);
        $this->assertSame('triggered', $this->byRule($old, 'posts_latest_older_than_threshold')['result']);

        $recent = $this->evaluate(['posts' => $this->item([
            ['post_text' => 'Fresh', 'observed_at' => '2026-12-08T00:00:00+00:00'],
        ], EvidenceState::OBSERVED, 'partial')]);
        $this->assertSame('not_triggered', $this->byRule($recent, 'posts_latest_older_than_threshold')['result']);
    }

    public function test_duplicate_review_ids_and_unanswered_reviews_are_detected(): void
    {
        $duplicate = $this->evaluate(['reviews' => $this->item([
            ['review_id' => 'same', 'review_text' => 'a', 'observed_at' => '2026-12-01T00:00:00+00:00'],
            ['review_id' => 'same', 'review_text' => 'b', 'observed_at' => '2026-12-02T00:00:00+00:00'],
        ], EvidenceState::OBSERVED, 'partial')]);
        $this->assertSame('triggered', $this->byRule($duplicate, 'reviews_duplicate_ids')['result']);

        $unanswered = $this->evaluate(['reviews_unanswered' => $this->item([
            ['review_id' => 'one'], ['review_id' => 'two'],
        ], EvidenceState::OBSERVED, 'partial')]);
        $this->assertSame('triggered', $this->byRule($unanswered, 'reviews_unanswered')['result']);
    }

    public function test_service_area_business_without_address_is_not_a_defect(): void
    {
        $findings = $this->evaluate(
            ['profile.address' => $this->item(null, EvidenceState::CONFIRMED_EMPTY, 'complete')],
            ['service_area_business' => true, 'business_identity' => 'place:p1'],
        );

        $this->assertSame('not_applicable', $this->byRule($findings, 'public_address_missing')['result']);
    }

    public function test_wheelchair_rule_does_not_apply_without_customer_facing_premises(): void
    {
        $findings = $this->evaluate(
            ['profile.wheelchair_accessible' => $this->item(null, EvidenceState::UNKNOWN, 'complete')],
            ['has_customer_facing_premises' => false],
        );

        $this->assertSame('not_applicable', $this->byRule($findings, 'public_wheelchair_attribute_unset')['result']);
    }

    public function test_profile_change_detects_real_change_but_not_harmless_formatting(): void
    {
        $changed = $this->evaluate([
            'snapshots.current.content_hash' => $this->item('def', EvidenceState::OBSERVED, 'complete'),
            'snapshots.previous.content_hash' => $this->item('abc', EvidenceState::OBSERVED, 'complete'),
        ]);
        $this->assertSame('triggered', $this->byRule($changed, 'profile_changed_between_snapshots')['result']);

        $formatting = $this->evaluate([
            'authorized.website' => $this->item('HTTPS://Example.com/path/?utm_source=x&gclid=1', EvidenceState::OBSERVED, 'complete'),
            'profile.website' => $this->item('https://example.com/path/', EvidenceState::OBSERVED, 'complete'),
        ]);
        $this->assertSame('not_triggered', $this->byRule($formatting, 'public_website_authorized_conflict')['result']);
    }

    public function test_wrong_business_identity_is_not_applicable(): void
    {
        $findings = $this->evaluate(
            ['profile.total_photos' => $this->item(0, EvidenceState::EXPLICIT_ZERO, 'complete', 'place:other')],
            ['business_identity' => 'place:p1'],
        );

        $this->assertSame('not_applicable', $this->byRule($findings, 'public_photo_count_zero')['result']);
    }

    public function test_stale_evidence_is_insufficient(): void
    {
        $findings = $this->evaluate(
            ['profile.total_photos' => $this->item(5, EvidenceState::OBSERVED, 'complete', 'place:p1', '2020-01-01T00:00:00+00:00')],
            ['business_identity' => 'place:p1'],
            Carbon::parse('2026-12-09T00:00:00+00:00'),
        );

        $this->assertSame('insufficient_evidence', $this->byRule($findings, 'public_photo_count_limited')['result']);
    }

    public function test_coverage_uses_valid_observation_allowlist(): void
    {
        $findings = $this->evaluate(['rankings' => $this->item([
            ['query' => 'dentist', 'position' => 1, 'state' => 'observed'],
            ['query' => 'dentist', 'position' => 2, 'state' => 'observed'],
            ['query' => 'dentist', 'position' => null, 'state' => 'observed'],
            ['query' => 'dentist', 'position' => null, 'state' => 'provider_failure'],
        ], EvidenceState::OBSERVED, 'partial')]);

        $this->assertSame('not_triggered', $this->byRule($findings, 'geo_top_three_under_threshold')['result']);
        $this->assertSame(66.67, $this->byRule($findings, 'geo_top_three_under_threshold')['observed_value']);
    }

    public function test_invalid_rule_definitions_are_rejected(): void
    {
        $findings = $this->evaluator->evaluate([[
            'id' => 'bad',
            'version' => '1',
            'feature_key' => 'x',
            'description' => 'bad',
            'evaluator' => 'unknown',
            'operator' => 'is',
            'threshold' => 'empty',
            'severity' => 'low',
            'classification' => 'greplio_best_practice',
            'customer_message' => 'x',
            'action_key' => null,
            'requires_owner_approval' => false,
            'path' => 'profile.x',
            'evidence_paths' => ['profile.x'],
        ]], [], [], now('UTC'));

        $this->assertSame('invalid_rule', $findings[0]['result']);
        $this->assertNotEmpty($findings[0]['validation_errors']);
    }

    public function test_threshold_override_activates_and_rolls_back_without_php_edit(): void
    {
        $overrides = app(DeterministicRuleOverrides::class);

        $overrides->apply('posts_latest_older_than_threshold', ['threshold' => 14]);
        $registry = app(DeterministicAuditRuleRegistry::class);
        $this->assertSame(14, $registry->definition('posts_latest_older_than_threshold')['threshold']);

        $this->assertTrue($overrides->rollback('posts_latest_older_than_threshold'));
        $this->assertSame(30, app(DeterministicAuditRuleRegistry::class)->definition('posts_latest_older_than_threshold')['threshold']);
    }

    public function test_rating_distribution_reconciliation_and_service_currency_consistency(): void
    {
        $mismatch = $this->evaluate(['profile.rating.distribution_reconciles' => $this->item(false, EvidenceState::OBSERVED, 'complete')]);
        $this->assertSame('triggered', $this->byRule($mismatch, 'rating_distribution_reconciles')['result']);

        $consistent = $this->evaluate(['profile.services.currency_inconsistent' => $this->item(false, EvidenceState::OBSERVED, 'complete')]);
        $this->assertSame('not_triggered', $this->byRule($consistent, 'service_price_currency_inconsistent')['result']);
    }

    public function test_duplicate_service_titles_and_missing_service_descriptions_are_detected(): void
    {
        $duplicates = $this->evaluate(['profile.services' => $this->item([
            ['title' => 'Consulting', 'snippet' => 'a'],
            ['title' => 'Consulting', 'snippet' => 'b'],
        ], EvidenceState::OBSERVED, 'partial')]);
        $this->assertSame('triggered', $this->byRule($duplicates, 'services_duplicate_titles')['result']);

        $missingDescriptions = $this->evaluate(
            ['profile.services_missing_description' => $this->item([['title' => 'Consulting']], EvidenceState::OBSERVED, 'complete')],
            ['has_services' => true],
        );
        $this->assertSame('triggered', $this->byRule($missingDescriptions, 'services_missing_descriptions')['result']);
    }

    /**
     * @param  array<string, array<string, mixed>>  $evidence
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    private function evaluate(array $evidence, array $context = [], ?Carbon $referenceTime = null): array
    {
        return $this->evaluator->evaluateAll($evidence, $context, $referenceTime ?? Carbon::parse('2026-12-09T00:00:00+00:00'));
    }

    private function item(mixed $value, EvidenceState $state, string $completeness = 'unknown', string $identity = 'place:p1', ?string $observedAt = '2026-12-09T00:00:00+00:00'): array
    {
        return [
            'evidence_id' => substr(hash('sha256', $identity.'|dataforseo|x|'.json_encode($value)), 0, 24),
            'evidence_key' => 'x',
            'state' => $state->value,
            'value' => $value,
            'business_identity' => $identity,
            'provider' => 'dataforseo',
            'snapshot_id' => null,
            'observed_at' => $observedAt,
            'fresh_until' => null,
            'completeness' => $completeness,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<string, mixed>
     */
    private function byRule(array $findings, string $ruleId): array
    {
        return collect($findings)->firstWhere('rule_id', $ruleId) ?? [];
    }
}
