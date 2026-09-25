<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Pages\Reports;
use App\Models\CustomerIssue;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use App\Services\Greplio\Reporting\PerformanceMatrixService;
use App\Services\Greplio\Reports\ReportTruthPacketBuilder;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

/**
 * Step 38A.2 — Reports consume the canonical grouped Customer Issues truth.
 */
class CustomerIssuesReportsParityStep38a2Test extends FeatureTest
{
    public function test_new_report_uses_grouped_board_truth_not_raw_issue_rows(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        // 6 raw analysed review rows for ONE canonical problem.
        $this->rawIssue($tenant, $location, CustomerIssueStatus::NEEDS_ATTENTION, 'WAIT_TIME', 6);
        // 3 raw rows for a second problem that is only being watched.
        $this->rawIssue($tenant, $location, CustomerIssueStatus::WATCHING, 'STAFF_BEHAVIOR', 3, offset: 10);

        $board = app(CustomerIssueProblemBoard::class)->counts($tenant);
        $this->assertSame(2, $board['all'], 'raw rows collapse into 2 canonical problems');
        $this->assertSame(9, CustomerIssue::query()->where('tenant_id', $tenant->id)->count());

        $packet = $this->packet($tenant, [$location->id]);

        $this->assertSame(2, $packet['customer_problems']['total']);
        $this->assertSame(1, $packet['customer_problems']['needs_attention']);
        $this->assertSame(1, $packet['customer_problems']['watching']);
        $this->assertNotSame(9, $packet['customer_problems']['total'], 'raw issue rows never drive the problem count');

        $customerItems = collect($packet['needs_you'])->where('kind', 'customer_issue_open');
        $this->assertCount(1, $customerItems, 'only the needing-attention problem raises an action');
        $this->assertSame($location->id, (int) $customerItems->first()['location_id']);
        $this->assertSame('customer_issues', $customerItems->first()['cta_target']);
    }

    public function test_watching_only_location_is_not_promoted_to_needs_attention(): void
    {
        [$tenant, $user, $watchingLocation, $attentionLocation] = $this->fixture();

        $this->rawIssue($tenant, $watchingLocation, CustomerIssueStatus::WATCHING, 'WAIT_TIME', 2);
        $this->rawIssue($tenant, $attentionLocation, CustomerIssueStatus::NEEDS_ATTENTION, 'STAFF_BEHAVIOR', 2, offset: 10);

        $packet = $this->packet($tenant, [$watchingLocation->id, $attentionLocation->id]);
        $customerItems = collect($packet['needs_you'])->where('kind', 'customer_issue_open');

        $this->assertCount(1, $customerItems);
        $this->assertSame($attentionLocation->id, (int) $customerItems->first()['location_id']);
        $this->assertFalse($customerItems->contains(fn (array $item): bool => (int) $item['location_id'] === $watchingLocation->id));

        $rows = collect($packet['locations'])->keyBy('location_id');
        $this->assertSame(0, (int) $rows[$watchingLocation->id]['problems_needing_attention']);
        $this->assertSame(1, (int) $rows[$watchingLocation->id]['problems_watching']);
        $this->assertSame(1, (int) $rows[$attentionLocation->id]['problems_needing_attention']);
    }

    public function test_affected_locations_derive_from_the_same_groups_and_reports_match_the_board(): void
    {
        [$tenant, $user, $locationA, $locationB] = $this->fixture();

        $this->rawIssue($tenant, $locationA, CustomerIssueStatus::NEEDS_ATTENTION, 'WAIT_TIME', 3);
        $this->rawIssue($tenant, $locationB, CustomerIssueStatus::WATCHING, 'STAFF_BEHAVIOR', 2, offset: 10);

        $packet = $this->packet($tenant, [$locationA->id, $locationB->id]);
        $board = app(CustomerIssueProblemBoard::class)->counts($tenant);

        $this->assertSame($board['needs_attention'], $packet['customer_problems']['needs_attention']);
        $this->assertSame($board['watching'], $packet['customer_problems']['watching']);
        $this->assertSame($board['all'], $packet['customer_problems']['total']);
        $this->assertEqualsCanonicalizing(
            [$locationA->id, $locationB->id],
            $packet['customer_problems']['affected_locations'],
        );

        // Repeated-problem rows come from canonical groups, never raw rows.
        foreach ($packet['repeated_issues'] as $row) {
            $this->assertNotEmpty($row['issue_type']);
            $this->assertContains($row['statuses'][0], [CustomerIssueStatus::NEEDS_ATTENTION, CustomerIssueStatus::WATCHING, CustomerIssueStatus::RESOLVED]);
        }
    }

    public function test_reports_dashboard_and_customer_issues_share_one_problem_truth(): void
    {
        [$tenant, $user, $locationA, $locationB] = $this->fixture();

        $this->rawIssue($tenant, $locationA, CustomerIssueStatus::NEEDS_ATTENTION, 'WAIT_TIME', 4);
        $this->rawIssue($tenant, $locationB, CustomerIssueStatus::WATCHING, 'STAFF_BEHAVIOR', 3, offset: 10);

        $board = app(CustomerIssueProblemBoard::class)->counts($tenant);
        $packet = $this->packet($tenant, [$locationA->id, $locationB->id]);
        $matrix = app(PerformanceMatrixService::class)->forTenant($tenant, [$locationA->id, $locationB->id]);
        $strip = collect($matrix['current_status'])->keyBy('key');

        $this->assertSame((string) $board['needs_attention'], $strip['problems_needing_attention']['value']);
        $this->assertSame((string) $board['watching'], $strip['problems_watching']['value']);
        $this->assertSame($board['needs_attention'], $packet['customer_problems']['needs_attention']);
        $this->assertSame($board['watching'], $packet['customer_problems']['watching']);

        // The Customer Issues sidebar badge uses the same needs-attention truth.
        $this->act($tenant, $user);
        $this->assertSame((string) $board['needs_attention'], CustomerIssues::getNavigationBadge());
    }

    public function test_report_customer_issue_cta_opens_the_canonical_board(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $this->assertSame(
            CustomerIssues::getUrl(tenant: $tenant),
            Reports::attentionUrl('customer_issues'),
        );
    }

    public function test_historical_reports_are_not_mutated_by_new_report_generation(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $report = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'weekly',
            'period_start' => now()->subWeek()->toDateString(),
            'period_end' => now()->toDateString(),
            'location_scope' => 'all',
            'location_ids' => [],
            'summary_text' => 'Historical weekly report',
            'metrics' => [],
            'recommended_actions' => [],
            'facts' => ['legacy_issue_count' => 3],
            'generated_at' => now(),
            'status' => 'generated',
        ]);
        $before = $report->only(['id', 'facts', 'updated_at', 'status']);

        $this->packet($tenant, [$location->id]);

        $after = WeeklyReport::query()->whereKey($report->id)->first()->only(['id', 'facts', 'updated_at', 'status']);
        $this->assertSame($before['facts'], $after['facts'], 'historical persisted reports stay exactly as generated');
        $this->assertEquals($before['updated_at'], $after['updated_at']);
        $this->assertSame(1, WeeklyReport::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_report_generation_creates_no_staff_tasks_and_no_writes(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->rawIssue($tenant, $location, CustomerIssueStatus::NEEDS_ATTENTION, 'WAIT_TIME', 2);

        Http::preventStrayRequests();
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $before = [
            'tasks' => DB::table('reputation_tasks')->where('tenant_id', $tenant->id)->count(),
            'issues' => CustomerIssue::query()->where('tenant_id', $tenant->id)->count(),
            'reports' => WeeklyReport::query()->where('tenant_id', $tenant->id)->count(),
        ];

        $this->packet($tenant, [$location->id]);

        $this->assertSame($before['tasks'], DB::table('reputation_tasks')->where('tenant_id', $tenant->id)->count(), 'report generation never creates or mutates staff tasks');
        $this->assertSame($before['issues'], CustomerIssue::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame($before['reports'], WeeklyReport::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_report_problem_truth_is_tenant_and_location_scoped(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->rawIssue($tenant, $location, CustomerIssueStatus::NEEDS_ATTENTION, 'WAIT_TIME', 2);
        $this->rawIssue($otherTenant, $otherLocation, CustomerIssueStatus::NEEDS_ATTENTION, 'STAFF_BEHAVIOR', 5, offset: 10);

        $packet = $this->packet($tenant, [$location->id]);

        $this->assertSame(1, $packet['customer_problems']['total']);
        $this->assertSame([$location->id], $packet['customer_problems']['affected_locations']);
        $this->assertCount(1, collect($packet['needs_you'])->where('kind', 'customer_issue_open'));
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location, 3: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $locationA = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars']);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Harbour Grill']);

        return [$tenant, $user, $locationA, $locationB];
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function packet(Tenant $tenant, array $locationIds): array
    {
        return app(ReportTruthPacketBuilder::class)->build(
            $tenant,
            CarbonImmutable::now()->subDays(7),
            CarbonImmutable::now(),
            $locationIds,
            'weekly',
        );
    }

    /**
     * Raw analysed review rows for one canonical problem identity.
     */
    private function rawIssue(
        Tenant $tenant,
        Location $location,
        string $status,
        string $issueCode,
        int $count,
        int $offset = 0,
    ): void {
        foreach (range(1, $count) as $i) {
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 2,
                'created_at' => now()->subDays(2),
                'reviewed_at' => now()->subDays(2),
            ]);

            $issue = CustomerIssue::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'status' => $status,
                'created_at' => now()->subDays(2),
            ]);

            $issue->analysis()->update(['primary_issue_code' => $issueCode]);
        }
    }
}
