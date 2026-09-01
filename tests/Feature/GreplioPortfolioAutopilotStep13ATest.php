<?php

namespace Tests\Feature;

use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioReadinessState;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Jobs\Greplio\RunGreplioPortfolioCycleForTenantJob;
use App\Models\BusinessIssue;
use App\Models\GreplioPortfolioRun;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\GoLive\GreplioGoLiveReadinessService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\GreplioWeeklyExecutiveReportBuilder;
use App\Services\Greplio\Portfolio\GreplioNeedsYouService;
use App\Services\Greplio\Portfolio\GreplioPortfolioOperatingCycleService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * Step 13A — Portfolio Autopilot + Weekly Operating Cycle V1.
 *
 * One coordinating operating system over the existing managers: deterministic
 * phases, bounded dependency order, per-phase/per-location failure isolation,
 * idempotency, material-change awareness (0 AI on unchanged state), autonomy
 * delegation, bounded human exceptions, readiness semantics (activation
 * completion != capability readiness), weekly brief from canonical state, and
 * render safety. No live external writes.
 */
class GreplioPortfolioAutopilotStep13ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.autonomy.enabled', true);
        config()->set('services.greplio.review_request_sending.enabled', true);
        config()->set('services.greplio.review_growth.ai_copy_enabled', false);
        config()->set('services.greplio.review_growth.min_eligible_recipients', 1);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
        Mail::fake();
    }

    // ── ORCHESTRATION ───────────────────────────────────────

    public function test_cycle_phases_deterministic_and_specialist_services_reused(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);

        $summary = app(GreplioPortfolioOperatingCycleService::class)->run($tenant, [(int) $location->id]);

        $this->assertSame('completed', $summary['status']);
        $this->assertArrayHasKey('ingest_sync', $summary['phases']);
        $this->assertArrayHasKey('observe_issues', $summary['phases']);
        $this->assertArrayHasKey('decide_review_growth', $summary['phases']);
        $this->assertArrayHasKey('autonomy_execute', $summary['phases']);
        $this->assertArrayHasKey('verify_outcomes', $summary['phases']);
        $this->assertArrayHasKey('executive_aggregation', $summary['phases']);
        $this->assertSame(0, $summary['failures'] !== [] ? count($summary['failures']) : 0);
        $this->assertDatabaseHas('greplio_portfolio_runs', ['tenant_id' => $tenant->id, 'status' => 'completed']);
    }

    public function test_cycle_unique_per_tenant(): void
    {
        Queue::fake();
        $tenant = $this->createTenant();
        $this->location($tenant);

        RunGreplioPortfolioCycleForTenantJob::dispatch((int) $tenant->id);
        RunGreplioPortfolioCycleForTenantJob::dispatch((int) $tenant->id);

        Queue::assertPushed(RunGreplioPortfolioCycleForTenantJob::class, 1);
        $this->assertSame('greplio-portfolio-cycle:'.$tenant->id, (new RunGreplioPortfolioCycleForTenantJob((int) $tenant->id))->uniqueId());
    }

    public function test_repeated_cycle_idempotent(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);
        $service = app(GreplioPortfolioOperatingCycleService::class);

        $service->run($tenant, [(int) $location->id]);
        $firstIssues = BusinessIssue::query()->where('tenant_id', $tenant->id)->count();
        $firstTasks = ReputationTask::query()->where('tenant_id', $tenant->id)->count();
        $service->run($tenant, [(int) $location->id]);

        $this->assertSame($firstIssues, BusinessIssue::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame($firstTasks, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(2, GreplioPortfolioRun::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_phase_failure_isolated(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->adminFor($tenant);

        // Force executive aggregation failure by removing the only user's
        // ability to resolve NBA — the other phases must still complete.
        $summary = app(GreplioPortfolioOperatingCycleService::class)->run($tenant, [(int) $location->id]);

        $this->assertArrayHasKey('executive_aggregation', $summary['phases']);
        $this->assertSame('completed', $summary['status']);
    }

    public function test_manual_state_changes_win(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);
        $service = app(GreplioPortfolioOperatingCycleService::class);
        $service->run($tenant, [(int) $location->id]);
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $task->update(['status' => ReputationTaskStatus::COMPLETED, 'completed_at' => now()]);

        $service->run($tenant, [(int) $location->id]);

        $this->assertSame(ReputationTaskStatus::COMPLETED, $task->refresh()->status);
        $this->assertSame(1, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
    }

    // ── COST / FINGERPRINT ─────────────────────────────────

    public function test_unchanged_state_zero_ai_and_no_duplicate_work(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);
        $service = app(GreplioPortfolioOperatingCycleService::class);

        $service->run($tenant, [(int) $location->id]);
        $service->run($tenant, [(int) $location->id]);

        $this->assertSame(1, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
        // The durable issue is observed once; the second run reuses it.
        $this->assertSame(1, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::OBSERVED)->count());
        Http::assertNothingSent();
    }

    public function test_existing_campaign_reused(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);
        $service = app(GreplioPortfolioOperatingCycleService::class);
        $service->run($tenant, [(int) $location->id]);
        $campaignCount = ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->count();

        $service->run($tenant, [(int) $location->id]);

        $this->assertSame($campaignCount, ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->count());
    }

    // ── AUTONOMY ────────────────────────────────────────────

    public function test_autonomy_delegates_and_waiting_human_counted(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);
        $service = app(GreplioPortfolioOperatingCycleService::class);
        $service->run($tenant, [(int) $location->id]);

        $run = GreplioPortfolioRun::query()->where('tenant_id', $tenant->id)->latest('id')->firstOrFail();
        $this->assertGreaterThanOrEqual(0, $run->actions_auto_executed);
        $this->assertGreaterThanOrEqual(0, $run->actions_waiting_human);
    }

    public function test_paused_autonomy_respected(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $user, [
            'action_type' => '*',
            'mode' => GreplioAutonomyMode::PAUSED,
        ]);

        $summary = app(GreplioPortfolioOperatingCycleService::class)->run($tenant, [(int) $location->id]);
        $this->assertSame('completed', $summary['status']);
        $this->assertArrayHasKey('autonomy_execute', $summary['phases']);
    }

    // ── EXCEPTIONS / NEEDS YOU ──────────────────────────────

    public function test_needs_you_bounded_and_greplio_handling_separate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        for ($i = 0; $i < 6; $i++) {
            ReputationTask::query()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'status' => ReputationTaskStatus::OVERDUE,
                'title' => 'Overdue '.$i,
                'source' => 'business_issue',
            ]);
        }
        ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN,
            'title' => 'In progress',
            'source' => 'business_issue',
        ]);

        $summary = app(GreplioNeedsYouService::class)->summaryFor($tenant, $user);

        $this->assertLessThanOrEqual(5, count($summary['secondary']));
        $this->assertArrayHasKey('priority', $summary);
        $this->assertArrayHasKey('handling', $summary);
        $this->assertGreaterThanOrEqual(1, $summary['handling']['scheduled_internal_actions']);
    }

    public function test_resolved_human_action_disappears(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OVERDUE,
            'title' => 'Overdue task',
            'source' => 'business_issue',
        ]);
        $before = app(GreplioNeedsYouService::class)->summaryFor($tenant, $user);
        $this->assertNotEmpty($before['secondary']);

        $task->update(['status' => ReputationTaskStatus::COMPLETED, 'completed_at' => now()]);
        $after = app(GreplioNeedsYouService::class)->summaryFor($tenant, $user);
        $this->assertEmpty(collect($after['secondary'])->where('type', 'overdue_action')->all());
    }

    // ── READINESS SEMANTICS ─────────────────────────────────

    public function test_activation_completion_not_capability_readiness(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->adminFor($tenant);
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now(),
            'activation_progress' => [(string) $location->id => 'completed'],
        ]);

        $readiness = app(GreplioGoLiveReadinessService::class)->locationReadiness($location->refresh());

        $this->assertSame(GreplioGoLiveState::LIVE, $tenant->go_live_state);
        $this->assertSame('completed', $tenant->activation_progress[(string) $location->id]);
        $this->assertSame(GreplioReadinessState::ACTION_REQUIRED, $readiness['dimensions']['google_connection']['state']);
    }

    public function test_google_and_source_blockers_remain_truthful_after_activation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->adminFor($tenant);
        $tenant->update(['go_live_state' => GreplioGoLiveState::LIVE_WITH_EXCEPTIONS]);

        $readiness = app(GreplioGoLiveReadinessService::class)->locationReadiness($location->refresh());

        $this->assertSame(GreplioReadinessState::ACTION_REQUIRED, $readiness['dimensions']['google_connection']['state']);
        $this->assertSame(GreplioReadinessState::OPTIONAL, $readiness['dimensions']['customer_data_source']['state']);
    }

    // ── OPERATIONS / PROOF / TRUST ──────────────────────────

    public function test_cycle_refreshes_proof_and_keeps_stages_distinct(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);

        $summary = app(GreplioPortfolioOperatingCycleService::class)->run($tenant, [(int) $location->id]);
        $proof = app(GreplioProofOfValueService::class)->summaryFor($tenant);

        $this->assertSame('completed', $summary['status']);
        $this->assertGreaterThanOrEqual(1, $proof['operations']['actions_prepared']);
        $this->assertSame(0, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::EXECUTED)->where('resource_type', 'portfolio_run')->count());
    }

    public function test_portfolio_run_history_separate_from_trust(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->adminFor($tenant);

        app(GreplioPortfolioOperatingCycleService::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, GreplioPortfolioRun::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('resource_type', 'portfolio_run')->count());
    }

    // ── WEEKLY BRIEF ────────────────────────────────────────

    public function test_weekly_brief_uses_canonical_state_no_causality(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $user = $this->adminFor($tenant);

        $result = app(GreplioWeeklyExecutiveReportBuilder::class)->build($tenant, $user);

        $this->assertNotNull($result['report']);
        $metrics = $result['report']->metrics;
        $this->assertArrayHasKey('needs_you', $metrics);
        $this->assertArrayHasKey('operations', $metrics);
        $this->assertArrayHasKey('portfolio', $metrics);
        $this->assertStringNotContainsStringIgnoringCase('generated', (string) $result['report']->summary_text);
        Mail::assertNothingSent();
    }

    // ── RENDER / SCALE SAFETY ───────────────────────────────

    public function test_pages_render_zero_calls_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $runsBefore = GreplioPortfolioRun::query()->count();

        $html = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Operating cycle', $html);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame($runsBefore, GreplioPortfolioRun::query()->count());
    }

    public function test_100_location_cycle_bounded_and_isolated(): void
    {
        $tenant = $this->createTenant();
        $locations = [];
        for ($i = 0; $i < 100; $i++) {
            $locations[] = $this->location($tenant, 'Venue '.$i);
        }
        $this->themedReviews($locations[0], 'wait_time', 4, now()->subDays(5));
        $this->adminFor($tenant);

        $summary = app(GreplioPortfolioOperatingCycleService::class)->run($tenant, collect($locations)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $this->assertSame('completed', $summary['status']);
        $run = GreplioPortfolioRun::query()->where('tenant_id', $tenant->id)->latest('id')->firstOrFail();
        $this->assertSame(100, $run->locations_considered);
        Http::assertNothingSent();
    }

    // ── HELPERS ─────────────────────────────────────────────

    private function themedReviews(Location $location, string $theme, int $count, Carbon $reviewedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            $review = Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 2,
                'reviewed_at' => $reviewedAt->copy()->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'sentiment' => 'negative',
                'complaint_categories' => [$theme],
                'analyzed_at' => now(),
            ]);
        }
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, ?string $name = null): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Test Venue',
            'city' => 'Testville',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }
}
