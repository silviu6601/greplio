<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityStatus;
use App\Models\Location;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\ReportabilityPolicyPack;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Reportability\ReportabilityForensicArchiveService;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceEngine;
use App\Services\Greplio\Reportability\ReportabilityPolicyPackService;
use App\Support\Greplio\Reportability\LegacyCandidateReasoner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use RuntimeException;

/**
 * Step 27A.1 — one frozen policy pack, the official taxonomy, and the
 * NOT_REPORTABLE vs NOT_ENOUGH_EVIDENCE distinction.
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class ReportabilityPolicyPackStep27A1Test extends FeatureTest
{
    public function test_freezing_the_official_sources_creates_one_immutable_pinned_pack(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'support.google.com/*' => Http::response('<html><body>Google policy</body></html>', 200),
        ]);
        config()->set('services.greplio.google_review_policy_refresh_enabled', true);
        $policyPack = app(ReportabilityPolicyPackService::class);

        $pack = $policyPack->pinOfficialSnapshot();

        $this->assertSame(1, ReportabilityPolicyPack::query()->where('hash', $pack->hash)->count());
        $this->assertStringStartsWith('reportability-policy-pack:', $pack->version);
        $this->assertSame(64, mb_strlen($pack->hash));
        $this->assertNotNull($pack->refreshed_at);
        $this->assertSame(4, count((array) $pack->official_sources));
        $this->assertSame(ReportabilityPolicyCategory::codes(), array_column((array) $pack->categories, 'code'));

        // Re-freezing the same snapshot returns the frozen row, never a second one.
        $again = $policyPack->pinOfficialSnapshot(refresh: false);
        $this->assertSame($pack->id, $again->id);
        $this->assertSame(1, ReportabilityPolicyPack::query()->where('hash', $pack->hash)->count());

        // A frozen pack is immutable through Eloquent.
        $this->expectException(RuntimeException::class);
        $pack->update(['version' => 'tampered']);
    }

    public function test_a_frozen_pack_survives_cache_clearing_and_is_used_by_every_analysis(): void
    {
        Http::preventStrayRequests();
        Http::fake(['support.google.com/*' => Http::response('<html>policy</html>', 200)]);
        config()->set('services.greplio.google_review_policy_refresh_enabled', true);

        $policyPack = app(ReportabilityPolicyPackService::class);
        $frozen = $policyPack->pinOfficialSnapshot();
        $policyPack->usePinnedVersion($frozen->version);

        Cache::flush();

        // A cache clear cannot rotate the benchmark's pinned snapshot.
        $pack = $policyPack->pack();
        $this->assertSame($frozen->version, $pack['version']);
        $this->assertSame($frozen->hash, $pack['hash']);
        $this->assertTrue((bool) $pack['pinned']);

        [$tenant, $location] = $this->scenarioLocation();
        $first = $this->review($tenant, $location, 'The water was nice and wet.', 5);
        $second = $this->review($tenant, $location, 'This closed should. If I had said so.', 1);

        $this->mockRouter($this->structured([
            'reportability' => ReportabilityVerdict::NOT_REPORTABLE,
            'plain_reason' => 'A brief, harmless comment about the experience.',
            'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
        ]));

        app(ReportabilityIntelligenceEngine::class)->analyze($first);
        app(ReportabilityIntelligenceEngine::class)->analyze($second);

        $stored = ReportabilityIntelligenceAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('prompt_version', ReportabilityIntelligenceEngine::PROMPT_VERSION)
            ->get();

        $this->assertCount(2, $stored);
        $this->assertSame([$frozen->version], $stored->pluck('policy_pack_version')->unique()->values()->all());
        $this->assertSame([$frozen->hash], $stored->pluck('policy_pack_hash')->unique()->values()->all());
    }

    public function test_engine_schema_only_accepts_official_google_policy_categories(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [, , $review] = $this->scenario('Worst place ever.');
        $captured = [];

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use (&$captured): void {
            $mock->shouldReceive('run')->andReturnUsing(function (string $task, array $input, array $options) use (&$captured): GreplioAiResult {
                $captured['schema'] = $options['schema'] ?? [];
                $captured['system'] = (string) ($input['system'] ?? '');

                return new GreplioAiResult(
                    task: GreplioAiTask::REPORTABILITY_INTELLIGENCE,
                    provider: 'deepseek',
                    model: 'deepseek-v4-pro',
                    protocol: 'responses',
                    content: '{}',
                    structured: $this->structured(),
                    latencyMs: 1000.0,
                );
            });
        });

        app(ReportabilityIntelligenceEngine::class)->analyze($review, persist: false);

        $codes = array_values(array_filter(
            (array) data_get($captured, 'schema.properties.policy_category.enum', []),
            fn ($value): bool => is_string($value),
        ));

        $this->assertSame(ReportabilityPolicyCategory::codes(), $codes);
        $this->assertNotContains('low_quality_information', $codes);
        $this->assertNotContains('not_helpful', $codes);

        // The prompt names the real Google concepts and forbids the loose ones.
        $this->assertStringContainsString('Low quality information', (string) $captured['system']);
        $this->assertStringContainsString('unclear_content: text that lacks meaning', (string) $captured['system']);
        $this->assertStringContainsString('off_topic: general, political or social commentary', (string) $captured['system']);
        $this->assertStringContainsString('A review with a rating and no written text has no content basis at all', (string) $captured['system']);
    }

    public function test_legacy_candidate_patterns_are_classified_for_the_audit(): void
    {
        $ratingOnly = LegacyCandidateReasoner::explain([
            'has_text' => false,
            'rating' => 1,
            'current' => ['status' => 'insufficient_evidence', 'suggested_category' => 'not_helpful'],
        ]);
        $this->assertSame('rating_only_no_written_text', $ratingOnly['code']);

        $positiveKeyword = LegacyCandidateReasoner::explain([
            'has_text' => true,
            'rating' => 5,
            'current' => ['status' => 'not_reportable', 'suggested_category' => 'personal_information'],
        ]);
        $this->assertSame('positive_review_keyword_false_positive', $positiveKeyword['code']);

        $gateRejected = LegacyCandidateReasoner::explain([
            'has_text' => true,
            'rating' => 1,
            'current' => [
                'status' => 'needs_human_review',
                'suggested_category' => 'bullying_or_harassment',
                'category_gate_rejected' => true,
                'rejected_category_reason' => 'No personal attack against a specific identifiable person was found.',
            ],
        ]);
        $this->assertSame('weak_heuristic_signal_rejected_by_the_category_gate', $gateRejected['code']);

        $ordinary = LegacyCandidateReasoner::explain([
            'has_text' => true,
            'rating' => 1,
            'current' => ['status' => 'needs_human_review', 'analysis_source' => 'openai_v1'],
        ]);
        $this->assertSame('ordinary_customer_experience_complaint', $ordinary['code']);
    }

    public function test_forensic_archive_ships_the_calibration_sections_and_pinned_policy(): void
    {
        Http::preventStrayRequests();
        Http::fake(['support.google.com/*' => Http::response('<html>policy</html>', 200)]);
        config()->set('services.greplio.google_review_policy_refresh_enabled', true);

        $policyPack = app(ReportabilityPolicyPackService::class);
        $frozen = $policyPack->pinOfficialSnapshot();
        $policyPack->usePinnedVersion($frozen->version);

        [$tenant, $location] = $this->scenarioLocation();

        $strong = $this->review($tenant, $location, 'Call +1 (555) 010-9999 for a promo code, this is spam.', 1);
        ReportabilityIntelligenceAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $strong->id,
            'policy_pack_version' => $frozen->version,
            'policy_pack_hash' => $frozen->hash,
            'verdict' => ReportabilityVerdict::STRONG_CASE,
            'policy_category' => ReportabilityPolicyCategory::ADVERTISING_AND_SOLICITATION,
            'recommended_action' => ReportabilityAction::REPORT,
            'plain_reason' => 'The review is an advertisement with contact details.',
            'evidence_from_review' => ['Call +1 (555) 010-9999', 'promo code'],
            'customer_guidance' => 'Report the review as advertising and solicitation.',
        ]);

        $legacy = $this->review($tenant, $location, 'They were rude and slow.', 1);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $legacy->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'confidence_score' => 50,
        ]);
        ReportabilityIntelligenceAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $legacy->id,
            'policy_pack_version' => $frozen->version,
            'policy_pack_hash' => $frozen->hash,
            'verdict' => ReportabilityVerdict::NOT_REPORTABLE,
            'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
            'plain_reason' => 'Ordinary service complaint, no policy violation.',
        ]);

        $archive = app(ReportabilityForensicArchiveService::class);
        $dir = storage_path('app/greplio/reportability-intelligence-test');
        config()->set('services.greplio.reportability_archive_dir', $dir);
        config()->set('services.greplio.reportability_archive_path', $dir.'/'.ReportabilityForensicArchiveService::ARCHIVE_NAME);

        $result = $archive->build($tenant);

        $this->assertTrue($result['zip_valid']);
        $this->assertTrue($result['metrics']['single_policy_pack_version_used']);
        $this->assertSame($frozen->hash, $result['metrics']['policy']['hash']);
        $this->assertSame(1, $result['metrics']['report_recommendations']);

        $names = [];
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($result['zip']) === true);

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }
        $zip->close();

        $root = ReportabilityForensicArchiveService::ROOT_DIR_NAME.'/';

        foreach ([
            'policy/category-mapping.md',
            'vnext/non-not-reportable-audit.md',
            'vnext/review-evidence-recommendations.md',
            'vnext/review-214-and-153.md',
            'legacy/current-candidates-disagreements.md',
            'legacy/current-candidates-disagreements.json',
            'production/production-wiring.md',
            'production/production-wiring.json',
        ] as $expected) {
            $this->assertContains($root.$expected, $names, "Missing archive entry {$expected}");
        }

        $mapping = (string) File::get($result['root'].'/policy/category-mapping.md');
        $this->assertStringContainsString('low_quality_information', $mapping);
        $this->assertStringContainsString('not_helpful', $mapping);
        $this->assertStringContainsString('Fake engagement', $mapping);

        $legacyMd = (string) File::get($result['root'].'/legacy/current-candidates-disagreements.md');
        $this->assertStringContainsString('ordinary_customer_experience_complaint', $legacyMd);

        $manifest = json_decode((string) File::get($result['root'].'/MANIFEST.json'), true);
        $this->assertSame('27B', $manifest['step']);
        $this->assertSame($frozen->hash, $manifest['policy_pack_hash']);
        $this->assertTrue($manifest['policy_pack_frozen']);
        $this->assertContains('unclear_content', $manifest['policy_taxonomy']);
        $this->assertContains('low_quality_information', $manifest['retired_taxonomy_labels']);

        File::deleteDirectory($result['root']);
        File::delete($result['zip']);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function scenarioLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Step 27A.1 Policy Location',
        ]);

        return [$tenant, $location];
    }

    private function review(Tenant $tenant, Location $location, string $text, int $rating): Review
    {
        return Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_text' => $text,
            'reviewed_at' => now()->subDays(2),
        ]);
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: Review}
     */
    private function scenario(string $text): array
    {
        [$tenant, $location] = $this->scenarioLocation();

        return [$tenant, $location, $this->review($tenant, $location, $text, 1)];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function structured(array $overrides = []): array
    {
        return array_merge([
            'reportability' => ReportabilityVerdict::NOT_REPORTABLE,
            'policy_category' => null,
            'plain_reason' => 'Ordinary customer feedback, no policy issue.',
            'evidence_from_review' => [],
            'missing_evidence' => [],
            'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
            'customer_guidance' => 'Reply and recover the experience.',
            'sensitive' => false,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $structured
     */
    private function mockRouter(array $structured): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($structured): void {
            $mock->shouldReceive('run')->andReturn(new GreplioAiResult(
                task: GreplioAiTask::REPORTABILITY_INTELLIGENCE,
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'responses',
                content: json_encode($structured) ?: '{}',
                structured: $structured,
                requestId: 'test-request',
                inputTokens: 1200,
                outputTokens: 250,
                reasoningTokens: 60,
                latencyMs: 3000.0,
                finishReason: 'stop',
            ));
        });
    }
}
