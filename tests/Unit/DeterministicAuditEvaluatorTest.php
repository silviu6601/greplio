<?php

namespace Tests\Unit;

use App\Services\ProfileAudit\DeterministicAuditEvaluator;
use App\Services\ProfileAudit\DeterministicAuditRuleRegistry;
use Tests\TestCase;

class DeterministicAuditEvaluatorTest extends TestCase
{
    private DeterministicAuditEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->evaluator = new DeterministicAuditEvaluator(new DeterministicAuditRuleRegistry);
    }

    public function test_explicit_zero_is_distinct_from_missing_for_photo_count(): void
    {
        $zero = $this->finding('public_photo_count_zero', ['public' => ['total_photos' => 0]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $zero['result']);
        $this->assertSame(DeterministicAuditEvaluator::STATE_EXPLICIT_ZERO, $zero['evidence_state']);

        $missing = $this->finding('public_photo_count_zero', ['public' => []]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_INSUFFICIENT_EVIDENCE, $missing['result']);
        $this->assertSame(DeterministicAuditEvaluator::STATE_UNKNOWN, $missing['evidence_state']);
    }

    public function test_null_property_is_confirmed_empty_not_a_numeric_zero(): void
    {
        $finding = $this->finding('public_photo_count_zero', ['public' => ['total_photos' => null]]);

        $this->assertSame(DeterministicAuditEvaluator::RESULT_INSUFFICIENT_EVIDENCE, $finding['result']);
    }

    public function test_empty_array_triggers_explicit_empty_rule_but_missing_does_not(): void
    {
        $empty = $this->finding('authorized_services_explicit_empty', ['authorized' => ['service_items' => []]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $empty['result']);
        $this->assertSame(DeterministicAuditEvaluator::STATE_CONFIRMED_EMPTY, $empty['evidence_state']);

        $missing = $this->finding('authorized_services_explicit_empty', ['authorized' => []]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_INSUFFICIENT_EVIDENCE, $missing['result']);
    }

    public function test_posts_none_returned_and_old_post_age_are_separate_results(): void
    {
        $none = $this->finding('posts_none_returned', ['posts' => []]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $none['result']);

        $oldPost = $this->finding('posts_latest_older_than_threshold', ['posts' => [
            ['post_text' => 'Welcome', 'timestamp' => '2020-10-29 00:00:00 +00:00'],
        ]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $oldPost['result']);

        $recentPost = $this->finding('posts_latest_older_than_threshold', ['posts' => [
            ['post_text' => 'Fresh', 'timestamp' => now('UTC')->toIso8601String()],
        ]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_NOT_TRIGGERED, $recentPost['result']);
    }

    public function test_duplicate_review_ids_are_detected(): void
    {
        $duplicate = $this->finding('reviews_duplicate_ids', ['reviews' => [
            ['review_id' => 'same', 'review_text' => 'a'],
            ['review_id' => 'same', 'review_text' => 'b'],
        ]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $duplicate['result']);

        $unique = $this->finding('reviews_duplicate_ids', ['reviews' => [
            ['review_id' => 'one', 'review_text' => 'a'],
            ['review_id' => 'two', 'review_text' => 'b'],
        ]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_NOT_TRIGGERED, $unique['result']);
    }

    public function test_unanswered_reviews_are_counted_from_a_prepared_collection(): void
    {
        $finding = $this->finding('reviews_unanswered', ['reviews_unanswered' => [
            ['review_id' => 'one'],
            ['review_id' => 'two'],
        ]]);

        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $finding['result']);
        $this->assertSame(2, $finding['observed_value']);
    }

    public function test_field_change_detects_contradiction_and_snapshot_change(): void
    {
        $conflict = $this->finding('public_primary_category_conflict', [
            'authorized' => ['primary_category' => 'Dental clinic'],
            'public' => ['category' => 'Dentist'],
        ]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $conflict['result']);

        $changed = $this->finding('profile_changed_between_snapshots', [
            'snapshots' => [
                'previous' => ['content_hash' => 'abc'],
                'current' => ['content_hash' => 'def'],
            ],
        ]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $changed['result']);
    }

    public function test_coverage_percent_excludes_provider_failures(): void
    {
        $above = $this->finding('geo_top_three_under_threshold', ['rankings' => [
            ['position' => 1, 'status' => 'observed'],
            ['position' => 2, 'status' => 'observed'],
            ['position' => null, 'status' => 'not_observed_within_sampled_depth'],
        ]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_NOT_TRIGGERED, $above['result']);
        $this->assertSame(66.67, $above['observed_value']);

        $below = $this->finding('geo_top_three_under_threshold', ['rankings' => [
            ['position' => 5, 'status' => 'observed'],
            ['position' => 6, 'status' => 'observed'],
            ['position' => null, 'status' => 'provider_failure'],
        ]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $below['result']);
        $this->assertSame(0.0, $below['observed_value']);
    }

    public function test_missing_review_count_is_not_treated_as_zero(): void
    {
        $missing = $this->finding('reviews_count_zero', ['public' => ['rating' => ['value' => 4.7]]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_INSUFFICIENT_EVIDENCE, $missing['result']);

        $zero = $this->finding('reviews_count_zero', ['public' => ['rating' => ['votes_count' => 0]]]);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $zero['result']);
    }

    public function test_evaluation_is_stateless_and_tenant_isolated(): void
    {
        $first = $this->evaluator->evaluateAll(['public' => ['total_photos' => 0]]);
        $second = $this->evaluator->evaluateAll(['public' => ['total_photos' => 96]]);

        $this->assertSame(DeterministicAuditEvaluator::RESULT_TRIGGERED, $this->byRule($first, 'public_photo_count_zero')['result']);
        $this->assertSame(DeterministicAuditEvaluator::RESULT_NOT_TRIGGERED, $this->byRule($second, 'public_photo_count_zero')['result']);
    }

    public function test_registry_version_is_sourced_from_configuration(): void
    {
        $registry = new DeterministicAuditRuleRegistry;

        $this->assertSame(config('profile_audit.rules_version'), $registry->version());
        $this->assertSame($registry->version(), $registry->definition('public_photo_count_zero')['version']);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function finding(string $ruleId, array $payload): array
    {
        return $this->byRule($this->evaluator->evaluateAll($payload), $ruleId);
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array<string, mixed>
     */
    private function byRule(array $findings, string $ruleId): array
    {
        return collect($findings)->firstWhere('rule_id', $ruleId);
    }
}
