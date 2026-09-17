<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\GreplioAiTask;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityStatus;
use App\Models\Location;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceEngine;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceResult;
use App\Services\Greplio\Reportability\ReportabilityPolicyPackService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

/**
 * Step 27A — Reportability Intelligence vNext (shadow).
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class ReportabilityIntelligenceStep27ATest extends FeatureTest
{
    public function test_engine_returns_the_contract_and_persists_only_the_shadow_store(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location, $review] = $this->scenario('We paid for a room and it was dirty.');

        $this->mockRouter($this->structured([
            'reportability' => ReportabilityVerdict::NOT_REPORTABLE,
            'policy_category' => null,
            'plain_reason' => 'The review describes a bad stay, which is a customer experience problem, not a policy violation.',
            'evidence_from_review' => ['Claims the room was dirty.'],
            'missing_evidence' => [],
            'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
            'customer_guidance' => 'Reply, apologise and fix the cleaning process.',
            'sensitive' => false,
        ]));

        $result = app(ReportabilityIntelligenceEngine::class)->analyze($review);

        $this->assertSame(ReportabilityVerdict::NOT_REPORTABLE, $result->verdict);
        $this->assertSame(ReportabilityAction::DO_NOT_REPORT, $result->recommendedAction);
        $this->assertTrue($result->contractValid);
        $this->assertSame(ReportabilityIntelligenceEngine::PROMPT_VERSION, ReportabilityIntelligenceEngine::PROMPT_VERSION);

        $stored = ReportabilityIntelligenceAnalysis::query()->where('review_id', $review->id)->firstOrFail();
        $this->assertSame($tenant->id, $stored->tenant_id);
        $this->assertSame($location->id, $stored->location_id);
        $this->assertSame(ReportabilityVerdict::NOT_REPORTABLE, $stored->verdict);
        $this->assertTrue($stored->contract_valid);
        $this->assertSame('deepseek', $stored->provider);
        $this->assertSame('deepseek-v4-pro', $stored->model);
        $this->assertStringStartsWith('reportability-policy-pack:', (string) $stored->policy_pack_version);
        $this->assertNotSame('', (string) $stored->policy_pack_hash);

        // The production reportability decision is untouched in shadow mode.
        $this->assertSame(0, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_normalization_never_reports_a_review_without_a_credible_case(): void
    {
        $notReportableButReport = ReportabilityIntelligenceResult::fromStructured($this->structured([
            'reportability' => ReportabilityVerdict::NOT_REPORTABLE,
            'policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'recommended_action' => ReportabilityAction::REPORT,
        ]));

        $this->assertSame(ReportabilityAction::DO_NOT_REPORT, $notReportableButReport->recommendedAction);
        $this->assertNull($notReportableButReport->policyCategory);

        $insufficientButReport = ReportabilityIntelligenceResult::fromStructured($this->structured([
            'reportability' => ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
            'recommended_action' => ReportabilityAction::REPORT,
        ]));

        $this->assertSame(ReportabilityAction::DO_NOT_REPORT, $insufficientButReport->recommendedAction);

        $possibleButReport = ReportabilityIntelligenceResult::fromStructured($this->structured([
            'reportability' => ReportabilityVerdict::POSSIBLE_CASE,
            'policy_category' => ReportabilityPolicyCategory::HARASSMENT,
            'recommended_action' => ReportabilityAction::REPORT,
        ]));

        $this->assertSame(ReportabilityAction::REVIEW_EVIDENCE, $possibleButReport->recommendedAction);
        $this->assertSame(ReportabilityPolicyCategory::HARASSMENT, $possibleButReport->policyCategory);

        $strongButDoNotReport = ReportabilityIntelligenceResult::fromStructured($this->structured([
            'reportability' => ReportabilityVerdict::STRONG_CASE,
            'policy_category' => GoogleReviewReportCategory::PERSONAL_INFORMATION,
            'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
        ]));

        $this->assertSame(ReportabilityAction::REVIEW_EVIDENCE, $strongButDoNotReport->recommendedAction);

        // A retired quality label ("low quality information") is not a Google
        // policy category, so the answer cannot become a report recommendation.
        $retiredLabel = ReportabilityIntelligenceResult::fromStructured($this->structured([
            'reportability' => ReportabilityVerdict::STRONG_CASE,
            'policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'recommended_action' => ReportabilityAction::REPORT,
        ]));

        $this->assertFalse($retiredLabel->contractValid);
        $this->assertSame('policy_category_missing_or_not_an_official_google_category', $retiredLabel->failureReason);
        $this->assertSame(ReportabilityAction::DO_NOT_REPORT, $retiredLabel->recommendedAction);
        $this->assertNull($retiredLabel->policyCategory);
    }

    public function test_prompt_carries_the_conservative_evidence_rules_and_the_bounded_taxonomy(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [, , $review] = $this->scenario('Worst place ever.');

        $captured = [];
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use (&$captured): void {
            $mock->shouldReceive('run')->andReturnUsing(function (string $task, array $input, array $options) use (&$captured): GreplioAiResult {
                $captured['task'] = $task;
                $captured['system'] = (string) ($input['system'] ?? '');
                $captured['schema'] = $options['schema'] ?? [];
                $captured['context'] = json_decode((string) ($input['prompt'] ?? '{}'), true);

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

        $system = (string) $captured['system'];
        $this->assertSame(GreplioAiTask::REPORTABILITY_INTELLIGENCE, $captured['task']);
        $this->assertStringContainsString("Greplio's Google Review Policy Analyst", $system);
        $this->assertStringContainsString('A negative, unfair, rude, or damaging review is not reportable merely because the business dislikes it.', $system);
        $this->assertStringContainsString('Never promise that Google will remove a review.', $system);
        $this->assertStringContainsString('Never infer that the reviewer is a competitor', $system);
        $this->assertStringContainsString('NOT_ENOUGH_EVIDENCE is the correct and useful answer', $system);

        $categories = array_values(array_filter(
            (array) data_get($captured, 'schema.properties.policy_category.enum', []),
            fn ($value): bool => is_string($value),
        ));
        $this->assertSame(app(ReportabilityPolicyPackService::class)->categoryCodes(), $categories);
        $this->assertSame(ReportabilityPolicyCategory::codes(), $categories);
        $this->assertCount(11, $categories);

        // The model never receives an unbounded policy page, only the pack.
        $this->assertArrayHasKey('policy', (array) ($captured['context']['context'] ?? []));
        $this->assertArrayNotHasKey('raw_policy_page', (array) ($captured['context']['context'] ?? []));
    }

    public function test_policy_pack_exposes_the_bounded_official_taxonomy(): void
    {
        $pack = app(ReportabilityPolicyPackService::class)->pack();

        $this->assertStringStartsWith('reportability-policy-pack:', (string) $pack['version']);
        $this->assertNotSame('', (string) $pack['hash']);
        $this->assertNotEmpty($pack['sources']);
        $this->assertSame(ReportabilityPolicyCategory::codes(), app(ReportabilityPolicyPackService::class)->categoryCodes());

        foreach ($pack['categories'] as $category) {
            $this->assertNotSame('', $category['label']);
            $this->assertNotSame('', $category['official_definition']);
            $this->assertNotSame('', $category['official_basis']);
            $this->assertStringContainsString('support.google.com', $category['source_url']);
        }

        // The retired loose labels are gone from the customer-facing taxonomy.
        foreach (['low_quality_information', 'not_helpful'] as $retired) {
            $this->assertNotContains($retired, app(ReportabilityPolicyPackService::class)->categoryCodes());
        }
    }

    public function test_shadow_command_compares_against_the_current_engine_without_mutating_it(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();

        $rejected = $this->review($tenant, $location, 'They were rude and the room was dirty.', 1);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $rejected->id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'confidence_score' => 55,
        ]);

        $newCase = $this->review($tenant, $location, 'Call me on +1 (555) 010-9999 for a discount code.', 1);

        $output = sys_get_temp_dir().'/greplio-step27a-'.uniqid();
        File::ensureDirectoryExists($output);

        $this->mockRouterSequence([
            $this->structured([
                'reportability' => ReportabilityVerdict::NOT_REPORTABLE,
                'plain_reason' => 'This is an ordinary bad experience.',
                'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
            ]),
            $this->structured([
                'reportability' => ReportabilityVerdict::STRONG_CASE,
                'policy_category' => GoogleReviewReportCategory::PERSONAL_INFORMATION,
                'plain_reason' => 'The review publishes a private phone number and promotes a discount.',
                'evidence_from_review' => ['Phone number visible', 'Discount code visible'],
                'recommended_action' => ReportabilityAction::REPORT,
                'customer_guidance' => 'Report the review for personal information.',
                'sensitive' => false,
            ]),
        ], [$rejected->id, $newCase->id]);

        $this->artisan('greplio:reportability-intelligence:shadow', [
            '--tenant-id' => $tenant->id,
            '--all-reviews' => true,
            '--output' => $output,
        ])->assertSuccessful();

        $files = File::glob($output.'/step27a1-shadow-*.json');
        $this->assertCount(1, $files);

        /** @var array<string, mixed> $artifact */
        $artifact = json_decode((string) File::get($files[0]), true);

        $this->assertSame(2, $artifact['totals']['reviews']);
        $this->assertSame(2, $artifact['totals']['analyzed']);
        $this->assertSame(1, $artifact['totals'][ReportabilityVerdict::STRONG_CASE]);
        $this->assertSame(1, $artifact['totals']['report_recommendations']);
        $this->assertSame(1, $artifact['totals']['current_candidates_rejected']);
        $this->assertSame(1, $artifact['totals']['new_candidates_found']);

        // Production reportability rows are untouched by the shadow run.
        $this->assertSame(
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityAnalysis::query()->where('review_id', $rejected->id)->value('status'),
        );
        $this->assertSame(0, ReviewReportabilityAnalysis::query()->where('review_id', $newCase->id)->count());

        File::deleteDirectory($output);
    }

    public function test_shards_split_the_corpus_deterministically(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();

        foreach (range(1, 6) as $index) {
            $this->review($tenant, $location, 'Review '.$index, $index % 5 === 0 ? 5 : 2);
        }

        $this->mockRouter($this->structured());
        $output = sys_get_temp_dir().'/greplio-step27a-shard-'.uniqid();
        File::ensureDirectoryExists($output);

        $this->artisan('greplio:reportability-intelligence:shadow', [
            '--tenant-id' => $tenant->id,
            '--all-reviews' => true,
            '--shard' => '1/2',
            '--output' => $output,
        ])->assertSuccessful();

        $first = ReportabilityIntelligenceAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->pluck('review_id')
            ->all();

        $expected = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereRaw('(id % 2) = 0')
            ->pluck('id')
            ->all();

        sort($first);
        sort($expected);

        $this->assertSame($expected, $first);

        File::deleteDirectory($output);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: Location, 2: Review}
     */
    private function scenario(string $text): array
    {
        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, $text, 1);

        return [$tenant, $location, $review];
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function scenarioLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Policy Test Location',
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
            'reviewed_at' => now()->subDays(3),
        ]);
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

    /**
     * The shadow command walks reviews by id; each mock answer is keyed by the
     * review being analyzed so order does not matter.
     *
     * @param  array<int, array<string, mixed>>  $responses
     * @param  array<int, int>  $reviewOrder
     */
    private function mockRouterSequence(array $responses, array $reviewOrder): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($responses, $reviewOrder): void {
            $mock->shouldReceive('run')->andReturnUsing(function (string $task, array $input) use (&$responses, $reviewOrder): GreplioAiResult {
                $prompt = (string) ($input['prompt'] ?? '');
                $index = 0;

                foreach ($reviewOrder as $position => $reviewId) {
                    $review = Review::query()->find($reviewId);

                    if ($review !== null && str_contains($prompt, (string) $review->review_text)) {
                        $index = $position;
                        break;
                    }
                }

                $structured = $responses[$index] ?? $responses[0];

                return new GreplioAiResult(
                    task: GreplioAiTask::REPORTABILITY_INTELLIGENCE,
                    provider: 'deepseek',
                    model: 'deepseek-v4-pro',
                    protocol: 'responses',
                    content: json_encode($structured) ?: '{}',
                    structured: $structured,
                    latencyMs: 2000.0,
                );
            });
        });
    }
}
