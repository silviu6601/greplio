<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReviewReportStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Jobs\Greplio\AnalyzeReviewReportabilityJob;
use App\Models\Location;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceEngine;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewReportabilityService;
use App\Services\Greplio\ReviewSyncService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 27B — Reportable Reviews production wiring + KISS UX.
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class ReportableReviewsProductionStep27BTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.reportability_canonical_enabled', true);
        config()->set('services.greplio.reportability_auto_analyze_enabled', true);
    }

    public function test_new_synced_review_queues_canonical_reportability_analysis(): void
    {
        Queue::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $provider = $this->fakeProvider([[
            'external_review_id' => 'reportability-review-1',
            'rating' => 1,
            'review_text' => 'This closed should. If I had said so.',
            'reviewer_name' => 'Queue Guest',
        ]]);

        app(ReviewSyncService::class)->sync($location, $provider);

        $review = Review::query()->where('external_review_id', 'reportability-review-1')->firstOrFail();

        Queue::assertPushed(
            AnalyzeReviewReportabilityJob::class,
            fn (AnalyzeReviewReportabilityJob $job): bool => $job->reviewId === $review->id,
        );
    }

    public function test_analysis_job_projects_the_canonical_case_and_skips_paid_calls_when_the_fingerprint_matches(): void
    {
        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, 'This closed should. If I had said so.', 1);

        $calls = 0;
        $this->mockRouter($this->structuredCase(), $calls);

        $this->runJob($review);
        $this->runJob($review);

        $this->assertSame(1, $calls, 'An unchanged review must not trigger a second paid analysis.');

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();
        $this->assertSame('vnext', $case->decision_engine);
        $this->assertSame(ReportableReviewCaseService::STATE_READY, $case->vnext_state);
        $this->assertSame('POSSIBLE_CASE', $case->vnext_verdict);
        $this->assertSame(ReportabilityPolicyCategory::UNCLEAR_CONTENT, $case->vnext_policy_category);
        $this->assertSame(ReportabilityAction::REVIEW_EVIDENCE, $case->vnext_recommended_action);
        $this->assertNotSame('', (string) $case->vnext_policy_pack_hash);
        $this->assertSame(ReportabilityIntelligenceEngine::PROMPT_VERSION, $case->vnext_prompt_version);

        // Legacy columns stay untouched for audit/rollback.
        $this->assertSame('not_checked', $case->status);
        $this->assertNull($case->recommended_policy_category);
        $this->assertSame(0, (int) $case->confidence_score);
    }

    public function test_materialized_corpus_does_not_trigger_a_paid_call_for_an_unchanged_review(): void
    {
        /*
         * The validated Step 27A.1 corpus rows were written before the
         * fingerprint column existed, so the stored analysis has no fingerprint
         * while the materialized production case row carries one. Neither an
         * unchanged review nor a job retry may pay for a second analysis.
         */
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);
        $review = $this->review($tenant, $location, 'This closed should. If I had said so.', 1);

        $analysis = $this->analysis(
            $tenant,
            $location,
            $review,
            'POSSIBLE_CASE',
            ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear enough to conflict with Google\'s unclear-content policy.',
            ['"This closed should. If I had said so."'],
        );
        $analysis->forceFill(['context_fingerprint' => null])->save();

        $cases = app(ReportableReviewCaseService::class);
        $cases->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();
        $this->assertNotSame('', (string) $case->vnext_context_fingerprint);
        $this->assertNotSame('', (string) $user->id);

        $this->mockRouter(null, $calls);
        $this->runJob($review, expectFailure: true);

        $this->assertSame(0, $calls, 'A materialized unchanged review must not trigger a paid analysis.');
        $this->assertSame('POSSIBLE_CASE', $case->refresh()->vnext_verdict);
        $this->assertSame('REVIEW_EVIDENCE', $case->vnext_recommended_action);
    }

    public function test_failed_analysis_is_retryable_and_never_becomes_a_case(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);
        $review = $this->review($tenant, $location, 'They were rude and the food was cold.', 1);

        $this->mockRouter(null, $calls);

        $this->runJob($review, expectFailure: true);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();
        $this->assertSame(ReportableReviewCaseService::STATE_FAILED, $case->vnext_state);
        $this->assertNull($case->vnext_verdict);
        $this->assertNotSame('', (string) $case->vnext_failure_reason);

        // A failed analysis is not a customer-facing case.
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertSame(0, ReviewReportabilityAnalysisResource::getEloquentQuery()
            ->where('review_id', $review->id)
            ->count());
    }

    public function test_materializer_projects_the_validated_corpus_without_provider_calls(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $possible = $this->review($tenant, $location, 'This closed should. If I had said so.', 1);
        $ordinary = $this->review($tenant, $location, 'The service was slow and the food arrived cold.', 1);
        $falsePositive = $this->review($tenant, $location, 'Great food, but note the credit card surcharge.', 5);

        $this->analysis($tenant, $location, $possible, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear enough to conflict with Google\'s unclear-content policy.',
            ['"This closed should. If I had said so."']);
        $this->analysis($tenant, $location, $ordinary, 'NOT_REPORTABLE', null,
            'An ordinary complaint about service and food.', []);
        $this->analysis($tenant, $location, $falsePositive, 'NOT_REPORTABLE', null,
            'A positive review that mentions a card surcharge.', []);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $result = app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $this->assertSame(3, $result['created']);
        $this->assertSame(3, ReviewReportabilityAnalysis::query()->where('tenant_id', $tenant->id)->count());

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $visible = ReviewReportabilityAnalysisResource::getEloquentQuery()->where('tenant_id', $tenant->id)->pluck('review_id')->all();
        $this->assertSame([$possible->id], $visible);
    }

    public function test_queue_shows_only_canonical_cases_in_plain_language(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $possible = $this->review($tenant, $location, 'This closed should. If I had said so.', 1, 'Case Guest');
        $ordinary = $this->review($tenant, $location, 'Waited 40 minutes and the food was cold.', 1, 'Ordinary Guest');

        $this->analysis($tenant, $location, $possible, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear enough to conflict with Google\'s unclear-content policy.',
            ['"This closed should. If I had said so."']);
        $this->analysis($tenant, $location, $ordinary, 'NOT_REPORTABLE', null, 'An ordinary complaint.', []);

        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $counts = ReviewReportabilityAnalysisResource::tabCounts();
        $this->assertSame(1, $counts['needs_review']);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertOk()
            ->assertSee('This closed should. If I had said so.')
            ->assertSee('Possible case')
            ->assertSee('Unclear content')
            ->assertSee('Review evidence')
            ->assertDontSee('Waited 40 minutes and the food was cold.')
            ->assertDontSee('POSSIBLE_CASE')
            ->assertDontSee('NOT_REPORTABLE')
            ->assertDontSee('confidence')
            ->assertDontSee('deepseek');
    }

    public function test_drawer_shows_the_review_the_policy_the_evidence_and_the_human_reporting_step(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $possible = $this->review($tenant, $location, 'This closed should. If I had said so.', 1, 'Drawer Guest');
        $this->analysis($tenant, $location, $possible, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear enough to conflict with Google\'s unclear-content policy.',
            ['"This closed should. If I had said so."']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $possible->id)->firstOrFail();

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->mountTableAction('reviewCase', $case)
            ->assertMountedActionModalSee([
                'Customer review',
                'Drawer Guest',
                'Why Greplio flagged it',
                'The wording may be unclear enough to conflict with Google\'s unclear-content policy.',
                'Google policy',
                'Unclear content',
                'Evidence',
                '"This closed should. If I had said so."',
                'Greplio recommends',
                'Review evidence',
                'Report status',
                'Not reported',
                'Greplio cannot submit a report to Google for you.',
            ])
            ->assertMountedActionModalDontSee([
                'POSSIBLE_CASE',
                'STRONG_CASE',
                'confidence',
                'deepseek',
                'policy_pack',
            ]);
    }

    public function test_manual_reporting_tracking_moves_the_case_to_the_reported_tab(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $possible = $this->review($tenant, $location, 'Call me on +1 (555) 010-9999 for a discount code.', 1, 'Reported Guest');
        $this->analysis($tenant, $location, $possible, 'POSSIBLE_CASE', ReportabilityPolicyCategory::ADVERTISING_AND_SOLICITATION,
            'The review is an advertisement with contact details.',
            ['Call me on +1 (555) 010-9999']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $possible->id)->firstOrFail();

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->callTableAction('markReported', $case)
            ->assertHasNoTableActionErrors();

        $case->refresh();
        $this->assertSame(ReviewReportStatus::REPORTED_MANUALLY, $case->report_status);
        $this->assertNotNull($case->manually_reported_at);
        $this->assertSame($user->id, $case->manually_reported_by);

        $counts = ReviewReportabilityAnalysisResource::tabCounts();
        $this->assertSame(0, $counts['needs_review']);
        $this->assertSame(1, $counts['reported']);
    }

    public function test_reopening_a_reported_case_clears_the_reported_tracking(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $possible = $this->review($tenant, $location, 'Call me on +1 (555) 010-9999 for a discount code.', 1, 'Reported Guest');
        $this->analysis($tenant, $location, $possible, 'POSSIBLE_CASE', ReportabilityPolicyCategory::ADVERTISING_AND_SOLICITATION,
            'The review is an advertisement with contact details.',
            ['Call me on +1 (555) 010-9999']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $possible->id)->firstOrFail();
        $reportability = app(ReviewReportabilityService::class);

        $reported = $reportability->markManuallyReported($case, $user);
        $this->assertNotNull($reported->manually_reported_at);

        $reopened = $reportability->updateReportStatus($reported, ReviewReportStatus::NOT_REPORTED, $user);

        $this->assertSame(ReviewReportStatus::NOT_REPORTED, $reopened->report_status);
        $this->assertNull($reopened->manually_reported_at);
        $this->assertNull($reopened->manually_reported_by);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $counts = ReviewReportabilityAnalysisResource::tabCounts();
        $this->assertSame(1, $counts['needs_review']);
        $this->assertSame(0, $counts['reported']);
    }

    public function test_rollback_switch_returns_the_legacy_reportability_dataset(): void
    {
        config()->set('services.greplio.reportability_canonical_enabled', false);

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);
        $legacy = $this->review($tenant, $location, 'The room was dirty and the staff were rude.', 1);

        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $legacy->id,
            'status' => 'needs_human_review',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $visible = ReviewReportabilityAnalysisResource::getEloquentQuery()
            ->where('tenant_id', $tenant->id)
            ->pluck('review_id')
            ->all();

        $this->assertSame([$legacy->id], $visible);
    }

    public function test_page_and_drawer_render_without_a_provider_call(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant);

        $possible = $this->review($tenant, $location, 'This closed should. If I had said so.', 1);
        $this->analysis($tenant, $location, $possible, 'POSSIBLE_CASE', ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'The wording may be unclear enough to conflict with Google\'s unclear-content policy.', ['"This closed should."']);
        app(ReportableReviewCaseService::class)->materializeTenant($tenant->id);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // Any provider attempt would throw: Http is faked and stray requests are
        // prevented, so a render-time AI call cannot pass silently.
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $case = ReviewReportabilityAnalysis::query()->where('review_id', $possible->id)->firstOrFail();

        Livewire::test(ListReviewReportabilityAnalyses::class)
            ->assertOk()
            ->mountTableAction('reviewCase', $case)
            ->assertOk();
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        return [$tenant, $user];
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function scenarioLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->location($tenant)];
    }

    private function location(Tenant $tenant, string $name = 'Reportability Location'): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function review(Tenant $tenant, Location $location, string $text, int $rating, string $reviewer = 'Guest'): Review
    {
        return Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_text' => $text,
            'reviewer_name' => $reviewer,
            'reviewed_at' => now()->subDays(2),
        ]);
    }

    /**
     * A stored canonical analysis, exactly as the validated corpus holds it.
     *
     * @param  array<int, string>  $evidence
     */
    private function analysis(
        Tenant $tenant,
        Location $location,
        Review $review,
        string $verdict,
        ?string $category,
        string $reason,
        array $evidence,
    ): ReportabilityIntelligenceAnalysis {
        return ReportabilityIntelligenceAnalysis::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'policy_pack_version' => 'reportability-policy-pack:test',
            'policy_pack_hash' => str_repeat('a', 64),
            'context_fingerprint' => 'fingerprint-'.fake()->unique()->randomNumber(6),
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-pro',
            'verdict' => $verdict,
            'policy_category' => $category,
            'plain_reason' => $reason,
            'evidence_from_review' => $evidence,
            'missing_evidence' => [],
            'recommended_action' => $verdict === 'POSSIBLE_CASE'
                ? ReportabilityAction::REVIEW_EVIDENCE
                : ReportabilityAction::DO_NOT_REPORT,
            'customer_guidance' => $verdict === 'POSSIBLE_CASE'
                ? 'Check the wording against Google\'s unclear-content examples before deciding.'
                : 'Reply and recover the experience.',
            'sensitive' => false,
            'contract_valid' => true,
            'analyzed_at' => now(),
            'review_occurred_at' => $review->reviewed_at,
        ]);
    }

    private function runJob(Review $review, bool $expectFailure = false): void
    {
        $job = new AnalyzeReviewReportabilityJob($review->id);

        try {
            app()->call([$job, 'handle']);
        } catch (\Throwable $exception) {
            if (! $expectFailure) {
                throw $exception;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function structuredCase(): array
    {
        return [
            'reportability' => 'POSSIBLE_CASE',
            'policy_category' => ReportabilityPolicyCategory::UNCLEAR_CONTENT,
            'plain_reason' => 'The wording may be unclear enough to conflict with Google\'s unclear-content policy.',
            'evidence_from_review' => ['"This closed should. If I had said so."'],
            'missing_evidence' => ['Whether the intended meaning survives the broken wording.'],
            'recommended_action' => ReportabilityAction::REVIEW_EVIDENCE,
            'customer_guidance' => 'Check the wording against Google\'s unclear-content examples before deciding.',
            'sensitive' => false,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $structured
     */
    private function mockRouter(?array $structured, ?int &$calls = null): void
    {
        $calls = 0;

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($structured, &$calls): void {
            $mock->shouldReceive('run')->andReturnUsing(function () use ($structured, &$calls): GreplioAiResult {
                $calls++;

                if ($structured === null) {
                    throw new \RuntimeException('provider error');
                }

                return new GreplioAiResult(
                    task: GreplioAiTask::REPORTABILITY_INTELLIGENCE,
                    provider: 'deepseek',
                    model: 'deepseek-v4-pro',
                    protocol: 'responses',
                    content: (string) json_encode($structured),
                    structured: $structured,
                    latencyMs: 1500.0,
                );
            });
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function fakeProvider(array $reviews): mixed
    {
        return new class($reviews) implements ReviewProviderInterface
        {
            /**
             * @param  array<int, array<string, mixed>>  $reviews
             */
            public function __construct(private array $reviews) {}

            public function providerSlug(): string
            {
                return 'reportability-test';
            }

            public function supportsReplyPublishing(): bool
            {
                return false;
            }

            public function fetchReviews(Location $location, $identity = null, array $options = []): array
            {
                return array_map(fn (array $review): array => array_merge([
                    'external_review_id' => 'review-'.fake()->uuid(),
                    'reviewer_name' => 'Customer',
                    'rating' => 5,
                    'rating_max' => 5,
                    'review_text' => 'Helpful service.',
                    'reviewed_at' => now(),
                    'owner_reply_text' => null,
                    'owner_replied_at' => null,
                    'is_answered' => false,
                    'synced_at' => now(),
                    'raw_payload' => ['source' => 'reportability-test'],
                ], $review), $this->reviews);
            }
        };
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
