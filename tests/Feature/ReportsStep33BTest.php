<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\LocationStatus;
use App\Constants\ReportPeriodType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Reports;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Reports\ReportViewService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use Mockery;

/**
 * Step 33B — the KISS executive Reports surface on top of the Step 33A truth
 * contract: compact page, grouped attention, canonical-first history, vNext
 * detail, and no AI call while rendering.
 */
class ReportsStep33BTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Executive Bar',
            'status' => LocationStatus::ACTIVE,
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.3,
            'review_count' => 210,
            'synced_at' => now(),
        ]);
        Review::factory()->count(4)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'reviewed_at' => CarbonImmutable::now()->subWeek()->startOfWeek()->addHours(12),
        ]);
        BusinessIssue::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'wait_time',
            'issue_key' => 'wait_time_'.$location->id,
            'title' => 'Wait time complaints',
            'summary' => 'Guests reported waiting longer than usual.',
            'severity' => 'medium',
            'status' => CustomerIssueStatus::NEEDS_ATTENTION,
            'current_period_count' => 2,
            'previous_period_count' => 1,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user, $location];
    }

    public function test_main_reports_page_renders_the_executive_hierarchy_without_ai(): void
    {
        [$tenant] = $this->actor();

        WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => '2026-09-14',
            'period_end' => '2026-09-20',
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Canonical weekly.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);

        $router = Mockery::mock(GreplioAiRouter::class);
        $router->shouldNotReceive('run');
        app()->instance(GreplioAiRouter::class, $router);

        Livewire::test(Reports::class)
            ->assertSee('Reports')
            ->assertSee('New reviews')
            ->assertSee('Needs your attention')
            ->assertSee('What changed')
            ->assertSee('Greplio handled')
            ->assertSee('Previous reports')
            ->assertSee('Report delivery')
            ->assertSee('Manage')
            ->assertSee('View report history')
            /* Legacy heavy sections are gone from the main reading flow. */
            ->assertDontSee('Automatic reports')
            ->assertDontSee('Delivery defaults')
            ->assertDontSee('Multi-location');

        $this->assertNotEmpty(app(ReportViewService::class)->historyRows($tenant, 5, true));

        /* Step 33B.1 — the Locations section renders the canonical rows. */
        $report = app(ReportViewService::class)->forPeriod($tenant, 'weekly');
        $this->assertNotEmpty($report['locations']);
        $this->assertSame(
            count(app(ReportViewService::class)->attentionLocationRows($report['packet'])),
            (int) collect($report['metrics'])->firstWhere('label', 'Locations need attention')['value'],
        );
    }

    public function test_attention_items_are_grouped_by_customer_job(): void
    {
        [$tenant, , $location] = $this->actor();

        $report = app(ReportViewService::class)->forPeriod($tenant, 'weekly');
        $groups = $report['attention_groups'];

        $issueGroup = collect($groups)->firstWhere('kind', 'customer_issue_open');

        $this->assertNotNull($issueGroup, 'open customer issues must be grouped');
        $this->assertSame(1, $issueGroup['count']);
        $this->assertContains('Executive Bar', $issueGroup['locations']);
        $this->assertSame('Review issues', $issueGroup['cta_label']);
    }

    public function test_metrics_never_invent_a_comparison_without_a_baseline(): void
    {
        [$tenant] = $this->actor();

        $metrics = app(ReportViewService::class)->forPeriod($tenant, 'weekly')['metrics'];

        $this->assertLessThanOrEqual(4, count($metrics));

        foreach ($metrics as $metric) {
            $this->assertNotEmpty($metric['label']);
            $this->assertNotSame('', $metric['value']);
        }

        /* "Locations monitored" and the attention count never carry a fake trend. */
        $monitored = collect($metrics)->firstWhere('label', 'Locations monitored');
        $this->assertNull($monitored['comparison']);
    }

    public function test_history_prefers_canonical_reports_and_keeps_legacy_accessible(): void
    {
        [$tenant] = $this->actor();

        WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => '2026-09-14',
            'period_end' => '2026-09-20',
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Canonical weekly.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);
        WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'week',
            'period_start' => '2026-09-15',
            'period_end' => '2026-09-22',
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Legacy window.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);

        $service = app(ReportViewService::class);
        $canonical = $service->historyRows($tenant, 5, true);
        $all = $service->historyRows($tenant, 10, false);

        $this->assertCount(1, $canonical);
        $this->assertSame('Weekly', $canonical[0]['type_label']);
        $this->assertSame('Automatic', $canonical[0]['origin_label']);

        $this->assertCount(2, $all);
        $this->assertContains('Earlier format', array_column($all, 'origin_label'));
    }

    public function test_report_detail_uses_the_executive_contract(): void
    {
        [$tenant] = $this->actor();

        $report = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => CarbonImmutable::now()->subWeek()->startOfWeek()->toDateString(),
            'period_end' => CarbonImmutable::now()->subWeek()->endOfWeek()->toDateString(),
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Legacy prose summary.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);

        $view = app(ReportViewService::class)->forStoredReport($report);

        $this->assertArrayHasKey('A_executive_summary', $view);
        $this->assertArrayHasKey('B_needs_your_attention', $view);
        $this->assertArrayHasKey('F_location_priorities', $view);
        $this->assertFalse((bool) $view['E_outcomes']['causation_claimed']);
        $this->assertSame('Automatic', $view['meta']['origin_label']);
        $this->assertTrue((bool) $view['meta']['canonical']);
        $this->assertNotEmpty($view['packet']['facts']);
    }

    public function test_attention_urls_are_permission_safe(): void
    {
        $this->actor();

        foreach (['reviews', 'customer_issues', 'review_requests', 'unknown'] as $target) {
            $this->assertNotSame('', Reports::attentionUrl($target));
        }
    }

    /**
     * Step 33B.2 — ONE canonical location-status contract.
     *
     * @return array{0: Tenant, 1: User, 2: Collection<int, Location>}
     */
    private function multiLocationTenant(): array
    {
        [$tenant, $user, $first] = $this->actor();

        $locations = collect([$first]);
        foreach (['Second Bar', 'Third Bar', 'Fourth Bar'] as $name) {
            $locations->push(Location::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => $name,
                'status' => LocationStatus::ACTIVE,
            ]));
        }

        return [$tenant, $user, $locations];
    }

    private function replyDraft(Tenant $tenant, Location $location): ReviewReplyDraft
    {
        /* A draft's location follows its review, so pin the review's location. */
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'reviewed_at' => CarbonImmutable::now()->subWeek()->startOfWeek()->addHours(12),
        ]);

        return ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);
    }

    private function campaignAwaitingApproval(Tenant $tenant, Location $location): ReviewRequestCampaign
    {
        return ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'approved_at' => null,
        ]);
    }

    private function issue(Tenant $tenant, Location $location): BusinessIssue
    {
        return BusinessIssue::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'wait_time',
            'issue_key' => 'wait_time_'.$location->id.'_'.uniqid(),
            'title' => 'Wait time complaints',
            'summary' => 'Guests reported waiting longer than usual.',
            'severity' => 'medium',
            'status' => CustomerIssueStatus::NEEDS_ATTENTION,
            'current_period_count' => 2,
            'previous_period_count' => 1,
        ]);
    }

    private function quieterReviews(Tenant $tenant, Location $location): void
    {
        /* Previous week has activity; the reported period has none. */
        Review::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'reviewed_at' => CarbonImmutable::now()->subWeeks(2)->startOfWeek()->addHours(12),
        ]);
    }

    private function statuses(Tenant $tenant): Collection
    {
        $report = app(ReportViewService::class)->forPeriod($tenant, 'weekly');

        return collect($report['locations'])->keyBy('location_name')->map(fn (array $row): string => $row['status']);
    }

    public function test_multiple_attention_types_deduplicate_into_one_location_row(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();
        $bar = $locations->first();
        $this->issue($tenant, $bar);
        $this->replyDraft($tenant, $bar);
        $this->campaignAwaitingApproval($tenant, $bar);

        $rows = collect(app(ReportViewService::class)->forPeriod($tenant, 'weekly')['locations'])
            ->where('location_id', $bar->id);

        $this->assertCount(1, $rows);
        $this->assertSame('NEEDS_YOU', $rows->first()['status']);
        /* The base fixture already tracks one issue at this location. */
        $this->assertSame(4, $rows->first()['attention_count']);
    }

    public function test_attention_status_takes_precedence_over_watching(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();
        $bar = $locations->first();
        $this->quieterReviews($tenant, $bar);
        $this->replyDraft($tenant, $bar);

        $this->assertSame('NEEDS_YOU', $this->statuses($tenant)[$bar->name]);
    }

    public function test_locations_need_attention_count_equals_needs_attention_rows(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();
        $this->replyDraft($tenant, $locations[1]);
        $this->campaignAwaitingApproval($tenant, $locations[2]);

        $report = app(ReportViewService::class)->forPeriod($tenant, 'weekly');
        $metric = (int) collect($report['metrics'])->firstWhere('label', 'Locations need attention')['value'];
        $needsAttentionRows = collect($report['locations'])->where('status', 'NEEDS_YOU')->count();

        $this->assertSame($needsAttentionRows, $metric);
        $this->assertGreaterThanOrEqual(2, $metric);
    }

    public function test_reply_approval_location_is_never_no_action_needed(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();
        $this->replyDraft($tenant, $locations[1]);

        $this->assertSame('NEEDS_YOU', $this->statuses($tenant)[$locations[1]->name]);
    }

    public function test_campaign_approval_location_is_never_no_action_needed(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();
        $this->campaignAwaitingApproval($tenant, $locations[2]);

        $this->assertSame('NEEDS_YOU', $this->statuses($tenant)[$locations[2]->name]);
    }

    public function test_watch_only_location_is_watching(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();
        $this->quieterReviews($tenant, $locations[3]);

        $statuses = $this->statuses($tenant);
        $this->assertSame('WATCHING', $statuses[$locations[3]->name]);
        $this->assertStringContainsString('monitoring', (string) collect(app(ReportViewService::class)->forPeriod($tenant, 'weekly')['locations'])->firstWhere('location_id', $locations[3]->id)['reason']);
    }

    public function test_location_with_no_action_and_no_watch_condition_is_no_action_needed(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();

        $this->assertSame('NO_ACTION', $this->statuses($tenant)[$locations->last()->name]);
    }

    public function test_overview_and_report_detail_share_the_same_location_statuses(): void
    {
        [$tenant, , $locations] = $this->multiLocationTenant();
        $this->replyDraft($tenant, $locations[1]);

        $report = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::WEEKLY,
            'period_start' => CarbonImmutable::now()->subWeek()->startOfWeek()->toDateString(),
            'period_end' => CarbonImmutable::now()->subWeek()->endOfWeek()->toDateString(),
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Weekly.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);

        $overview = collect(app(ReportViewService::class)->forPeriod($tenant, 'weekly')['locations'])->keyBy('location_id')->map->status;
        $detail = collect(app(ReportViewService::class)->forStoredReport($report)['locations'])->keyBy('location_id')->map->status;

        $this->assertSame($overview->toArray(), $detail->toArray());
        $this->assertSame('NEEDS_YOU', $detail[$locations[1]->id]);
    }

    public function test_created_by_never_shows_earlier_format(): void
    {
        [$tenant] = $this->actor();

        $legacy = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'week',
            'period_start' => '2026-09-15',
            'period_end' => '2026-09-22',
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Legacy.',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);

        $service = app(ReportViewService::class);

        $this->assertSame('Legacy', $service->createdByLabel($legacy));
        $this->assertSame('Earlier format', $service->originLabel($legacy));
        $this->assertNotSame($service->originLabel($legacy), $service->createdByLabel($legacy));
    }
}
