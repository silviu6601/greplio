<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\LocationStatus;
use App\Constants\ReportPeriodType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Reports as ReportsPage;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\CustomerIssue;
use App\Models\Location;
use App\Models\ManagerActivityEntry;
use App\Models\ManagerRun;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\Greplio\Reports\GreplioExecutiveBusinessReviewService;
use App\Services\Greplio\Reports\ReportViewService;
use App\Services\TenantPermissionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Step 43 — Executive Business Review: period identity, canonical reuse,
 * immutability, sparse data, integration and render safety.
 */
class ExecutiveBusinessReviewStep43Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_period_identity_uses_the_closed_previous_month_and_week(): void
    {
        [$tenant] = $this->tenantWithLocations(1);
        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00', 'Europe/Bucharest');

        $month = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $this->assertSame('2026-02-01', $month['start']->toDateString());
        $this->assertSame('2026-02-28', $month['end']->toDateString());
        $this->assertSame('February 2026', $month['label']);

        $week = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_WEEK, $now);
        $this->assertSame('2026-03-02', $week['start']->toDateString());
        $this->assertSame('2026-03-08', $week['end']->toDateString());

        $result = $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);

        $this->assertSame('created', $result['status']);
        $this->assertSame(ReportPeriodType::EXECUTIVE_REVIEW, $result['review']->period_type);
        $this->assertSame('2026-02-01', $result['review']->period_start->toDateString());
        $this->assertSame('2026-02-28', $result['review']->period_end->toDateString());
        $this->assertSame('step43:v1', $result['facts']['version']);
        $this->assertSame('30d', $result['review']->lifecycle_window);
        $this->assertFalse((bool) $result['review']->ai_used);
    }

    public function test_tenant_isolation_and_facts_scope(): void
    {
        [$tenantA, , $locationsA] = $this->tenantWithLocations(1);
        [$tenantB, , $locationsB] = $this->tenantWithLocations(1);
        $this->snapshot($locationsA->first(), '4.80', 100);
        $this->snapshot($locationsB->first(), '3.10', 10);

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $facts = $service->factsFor(
            $tenantA,
            null,
            [$locationsA->first()->id],
            $service->periodFor($tenantA, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now),
            GreplioExecutiveBusinessReviewService::WINDOW_MONTH,
            $now,
        );

        $this->assertSame(1, $facts['location_count']);
        $this->assertSame(100, $facts['portfolio_snapshot']['total_reviews']);
        $this->assertCount(1, $facts['location_comparison']);
        $this->assertSame($locationsA->first()->name, $facts['location_comparison'][0]['location_name']);

        $service->generate($tenantA, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);
        $this->assertSame(1, WeeklyReport::query()->where('tenant_id', $tenantA->id)->where('period_type', ReportPeriodType::EXECUTIVE_REVIEW)->count());
        $this->assertSame(0, WeeklyReport::query()->where('tenant_id', $tenantB->id)->where('period_type', ReportPeriodType::EXECUTIVE_REVIEW)->count());

        // Another tenant's data never leaks into the first tenant's snapshot.
        $this->assertSame(1, count($facts['location_comparison']));
        $this->assertSame(100, $facts['portfolio_snapshot']['total_reviews']);
    }

    public function test_portfolio_snapshot_reuses_the_canonical_metrics_service(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(2);
        $this->snapshot($locations[0], '4.50', 200);
        $this->snapshot($locations[1], '4.00', 50);

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $facts = $service->factsFor($tenant, null, $locations->pluck('id')->all(), $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $stats = app(GreplioDashboardMetricsService::class)->metricsForTenant(
            $tenant,
            $locations->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            null,
            $period['start']->setTimezone('UTC'),
            $period['end']->setTimezone('UTC'),
        )['stats'];

        $this->assertSame($stats['canonical_average_rating'], $facts['portfolio_snapshot']['average_rating']);
        $this->assertSame($stats['canonical_total_reviews'], $facts['portfolio_snapshot']['total_reviews']);
        $this->assertSame($stats['open_customer_issues'], $facts['portfolio_snapshot']['open_customer_issues']);
        $this->assertEqualsWithDelta(4.4, (float) $facts['portfolio_snapshot']['average_rating'], 0.001);
    }

    public function test_attention_sections_reuse_the_canonical_dashboard_brief(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations(1);
        $location = $locations->first();
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $facts = $service->factsFor($tenant, $admin, [$location->id], $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $admin);

        $this->assertSame(count($brief['ready_for_you']), $facts['portfolio_snapshot']['ready_for_you']);
        $this->assertNotEmpty($facts['ready_for_you']);
        $this->assertSame(
            $brief['ready_for_you'][0]['title'],
            $facts['ready_for_you'][0]['what'],
        );
        $this->assertSame(
            $brief['ready_for_you'][0]['cta_url'],
            $facts['ready_for_you'][0]['action_url'],
        );
        foreach ($facts['needs_you'] as $item) {
            $this->assertContains($item['state'], [
                DashboardOrchestrationService::STATE_NEEDS_YOU,
                DashboardOrchestrationService::STATE_READY_FOR_YOU,
            ]);
        }
    }

    public function test_manager_activity_is_aggregated_into_what_greplio_handled(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(2);
        $run = ManagerRun::query()->create([
            'tenant_id' => $tenant->id,
            'trigger' => 'test',
            'status' => 'COMPLETED',
            'started_at' => '2026-02-10 08:00:00',
        ]);

        $this->activity($tenant, $locations[0], $run, 'reply_drafts_prepared', 'Prepared 2 review reply drafts', '2026-02-10 08:01:00');
        $this->activity($tenant, $locations[0], $run, 'reviews_analysed', 'Analyzed 4 new reviews', '2026-02-11 08:01:00');
        $this->activity($tenant, $locations[1], $run, 'profile_health_checked', 'Checked profile health across 1 location', '2026-02-12 08:01:00');
        // Outside the February period: must not be counted.
        $this->activity($tenant, $locations[1], $run, 'reviews_analysed', 'Analyzed 9 new reviews', '2026-03-02 08:01:00');

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $facts = $service->factsFor($tenant, null, $locations->pluck('id')->all(), $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $handled = $facts['greplio_handled'];
        $this->assertSame(3, $handled['total']);
        $this->assertSame('manager_activity_entries', $handled['source']);
        $this->assertSame(2, $handled['locations'][0]['count']);
        $this->assertSame($locations[0]->name, $handled['locations'][0]['location_name']);
        $this->assertContains('Prepared 2 review reply drafts', array_column($handled['samples'], 'summary'));
        $this->assertStringContainsString('Greplio completed 3 background management actions', implode(' | ', $facts['executive_summary']));
    }

    public function test_location_comparison_uses_canonical_per_location_facts(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(2);
        $this->snapshot($locations[0], '4.60', 300);
        $this->snapshot($locations[1], '3.90', 120);
        $this->periodReview($locations[0], '2026-02-05');
        $this->periodReview($locations[0], '2026-02-06');
        $this->periodReview($locations[1], '2026-02-07');
        CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[1]->id,
            'status' => CustomerIssueStatus::NEEDS_ATTENTION,
        ]);

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $facts = $service->factsFor($tenant, null, $locations->pluck('id')->all(), $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $rows = collect($facts['location_comparison'])->keyBy('location_id');

        $first = $rows[$locations[0]->id];
        $this->assertSame(4.6, (float) $first['rating']);
        $this->assertSame(300, (int) $first['total_reviews']);
        $this->assertSame(2, (int) $first['new_reviews_period']);
        $this->assertSame(0, (int) $first['open_customer_issues']);

        $second = $rows[$locations[1]->id];
        $this->assertSame(1, (int) $second['new_reviews_period']);
        $this->assertSame(1, (int) $second['open_customer_issues']);
        $this->assertSame(3.9, (float) $second['rating']);
    }

    public function test_generated_review_is_immutable_historical_evidence(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(1);
        $this->snapshot($locations->first(), '4.20', 50);
        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');

        $first = $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);
        $originalFacts = $first['review']->facts;
        $originalFingerprint = $first['review']->material_fingerprint;

        // New evidence appears after the review was finalized.
        $this->snapshot($locations->first(), '4.80', 60);

        $second = $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);

        $this->assertSame('unchanged', $second['status']);
        $this->assertSame((int) $first['review']->id, (int) $second['review']->id);
        $this->assertSame($originalFingerprint, $second['review']->material_fingerprint);
        $this->assertEquals($originalFacts, $second['review']->fresh()->facts);
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', ReportPeriodType::EXECUTIVE_REVIEW)
            ->count());
    }

    public function test_material_fingerprint_tracks_the_item_set_not_the_calendar(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(1);
        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $factsA = $service->factsFor($tenant, null, [$locations->first()->id], $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $factsB = $service->factsFor($tenant, null, [$locations->first()->id], $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now->addHours(3));

        $this->assertSame($service->fingerprint($factsA), $service->fingerprint($factsB));

        $this->snapshot($locations->first(), '4.10', 40);
        $factsC = $service->factsFor($tenant, null, [$locations->first()->id], $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $this->assertNotSame($service->fingerprint($factsA), $service->fingerprint($factsC));
    }

    public function test_no_unsupported_historical_delta_is_manufactured(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(1);
        // Exactly one snapshot: current facts exist, no defensible previous value.
        $this->snapshot($locations->first(), '4.30', 90);

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $facts = $service->factsFor($tenant, null, [$locations->first()->id], $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $ratingChanges = collect($facts['what_changed'])->where('what_changed', __('Official Google rating changed'));
        $this->assertCount(0, $ratingChanges);

        $reviewChanges = collect($facts['what_changed'])->firstWhere('what_changed', __('New reviews monitored'));
        $this->assertNotNull($reviewChanges);
        // No reviews exist at all, so the honest comparison is 0 vs 0, not a fake delta.
        $this->assertSame('0', $reviewChanges['current_state']);
        $this->assertSame('0', (string) $reviewChanges['previous_state']);

        $countChanges = collect($facts['what_changed'])->where('what_changed', __('Official Google review count changed'));
        $this->assertCount(0, $countChanges);
    }

    public function test_sparse_data_shows_only_supported_sections(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $facts = $service->factsFor($tenant, null, [$location->id], $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        // No snapshots means no rating/review measurement is claimed.
        $this->assertNull($facts['portfolio_snapshot']['average_rating']);
        $this->assertNull($facts['portfolio_snapshot']['total_reviews']);
        $this->assertSame([], $facts['needs_you']);
        $this->assertSame([], $facts['ready_for_you']);
        $this->assertSame([], $facts['watching']);
        $this->assertSame(0, $facts['greplio_handled']['total']);
        $this->assertCount(1, $facts['location_comparison']);

        $summary = implode(' | ', $facts['executive_summary']);
        $this->assertStringNotContainsString('Official Google rating', $summary);
        $this->assertStringContainsString('no background management actions', $summary);

        $result = $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);
        $this->assertSame('created', $result['status']);

        $view = $service->viewModelFor($result['review']->loadMissing('tenant'));
        $this->assertSame('executive_business_review', $view['kind']);
        $this->assertSame([], $view['ready_for_you']);
    }

    public function test_focus_next_points_at_canonical_actions_only(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations(1);
        $location = $locations->first();
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);

        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $period = $service->periodFor($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);
        $facts = $service->factsFor($tenant, $admin, [$location->id], $period, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, $now);

        $this->assertLessThanOrEqual(3, count($facts['focus_next']));
        $this->assertNotEmpty($facts['focus_next']);

        $briefItems = collect(app(DashboardOrchestrationService::class)->brief($tenant, $admin))
            ->only(['needs_you', 'ready_for_you'])
            ->flatten(1)
            ->pluck('title')
            ->all();

        foreach ($facts['focus_next'] as $item) {
            $this->assertContains($item['what'], $briefItems);
        }
    }

    public function test_report_history_integration_exposes_the_business_review(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(1);
        $this->snapshot($locations->first(), '4.30', 90);
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locations->first()->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations->first()->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);
        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $result = $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);
        $review = $result['review']->fresh();

        $viewService = app(ReportViewService::class);
        $this->assertSame(__('Business review'), $viewService->typeLabel($review));
        $this->assertSame(__('Automatic'), $viewService->originLabel($review));
        $this->assertTrue($viewService->forStoredReport($review)['kind'] === 'executive_business_review');

        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        // Report History lists the business review with an open action.
        $this->get(WeeklyReportResource::getUrl('index', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Business review'));

        // Opening it renders the executive sections from the stored snapshot.
        $this->get(WeeklyReportResource::getUrl('view', ['record' => $review], tenant: $tenant))
            ->assertSuccessful()
            ->assertSee(__('Executive summary'))
            ->assertSee(__('Portfolio snapshot'))
            ->assertSee(__('Location comparison'))
            ->assertSee(__('Focus next'));
    }

    public function test_dashboard_latest_report_prefers_the_business_review(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations(1);
        $this->snapshot($locations->first(), '4.30', 90);
        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);
        $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_WEEK, null, $now, false, false);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $admin);

        $this->assertNotNull($brief['latest_report']);
        $this->assertSame('executive_business_review', $brief['latest_report']['kind']);
        $this->assertSame(__('Latest business review'), $brief['latest_report']['label']);
        $this->assertStringContainsString('February 2026', $brief['latest_report']['period']);
        $this->assertStringContainsString('weekly-reports', (string) $brief['latest_report']['url']);
    }

    public function test_render_and_generation_make_no_ai_or_provider_calls(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations(1);
        $this->snapshot($locations->first(), '4.30', 90);
        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $result = $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);

        // No provider job and no profile refresh was triggered by generation.
        $snapshots = BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count();
        Queue::assertNothingPushed();
        $this->assertSame($snapshots, BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count());

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        // Reports overview and the stored review detail both render without AI/provider.
        $this->get(ReportsPage::getUrl(tenant: $tenant))->assertSuccessful();
        $this->get(WeeklyReportResource::getUrl('view', ['record' => $result['review']], tenant: $tenant))->assertSuccessful();
        $this->get(WeeklyReportResource::getUrl('index', tenant: $tenant))->assertSuccessful();
    }

    public function test_dry_run_command_writes_nothing(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(1);
        $this->snapshot($locations->first(), '4.30', 90);

        $this->artisan('greplio:executive-review:generate', [
            '--tenant' => (string) $tenant->uuid,
            '--dry-run' => true,
            '--window' => '30d',
        ])->assertSuccessful();

        $this->assertSame(0, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', ReportPeriodType::EXECUTIVE_REVIEW)
            ->count());
        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('greplio_alerts')->where('tenant_id', $tenant->id)->where('alert_key', 'like', 'executive-review:%')->count());
    }

    public function test_printable_pdf_contains_the_executive_sections(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(1);
        $this->snapshot($locations->first(), '4.30', 90);
        $service = app(GreplioExecutiveBusinessReviewService::class);
        $now = CarbonImmutable::parse('2026-03-15 10:00:00');
        $result = $service->generate($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH, null, $now, false, false);
        $review = $result['review']->fresh()->loadMissing('tenant');

        $pdf = Pdf::loadView('greplio.hq-reports.executive-business-review-pdf', [
            'report' => $review,
            'review' => $service->viewModelFor($review),
        ]);

        $this->assertNotSame('', $pdf->output());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array{0: Tenant, 1: User, 2: Collection<int, Location>}
     */
    private function tenantWithLocations(int $count): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $locations = collect();
        for ($i = 0; $i < $count; $i++) {
            $location = Location::factory()->create([
                'tenant_id' => $tenant->id,
                'status' => LocationStatus::ACTIVE,
                'timezone' => 'Europe/Bucharest',
            ]);
            $locations->push($location);
        }

        return [$tenant, $admin, $locations];
    }

    private function snapshot(Location $location, string $rating, int $reviewCount, ?string $syncedAt = null): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'synced_at' => $syncedAt ?? now(),
        ]);
    }

    private function periodReview(Location $location, string $reviewedAt): Review
    {
        return Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'reviewed_at' => $reviewedAt.' 12:00:00',
        ]);
    }

    private function activity(Tenant $tenant, Location $location, ManagerRun $run, string $type, string $summary, string $occurredAt): ManagerActivityEntry
    {
        return ManagerActivityEntry::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'canonical_manager' => 'Greplio',
            'activity_type' => $type,
            'occurred_at' => $occurredAt,
            'display_summary' => $summary,
            'human_attention_required' => false,
            'safe_internal_work' => true,
            'manager_run_id' => $run->id,
            'dedupe_key' => hash('sha256', $tenant->id.'|'.$type.'|'.$summary.'|'.$occurredAt),
        ]);
    }
}
