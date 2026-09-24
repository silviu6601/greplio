<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Pages\Reports;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\Greplio\Tasks\ReputationTaskCanonicalSource;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 38A.1 — Customer Issues business-problem truth arbitration.
 */
class CustomerIssuesStep38a1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_non_problem_classifications_never_surface_but_stay_in_history(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $nonProblem = $this->issue($tenant, $location, CustomerIssueCode::NO_SPECIFIC_ISSUE, 'No specific issue identified.', now()->subDay());
        $realProblem = $this->issue($tenant, $location, CustomerIssueCode::OTHER, 'Seating policy restricted a party of three.', now()->subDay());

        $groups = app(CustomerIssueProblemBoard::class)->groups($tenant, $user);

        $this->assertCount(1, $groups, 'only the real problem surfaces');
        $this->assertSame('Other', $groups[0]['problem'], 'OTHER stays visible as a real, uncategorised problem');
        $this->assertSame(2, CustomerIssue::query()->where('tenant_id', $tenant->id)->count(), 'history is untouched');
        $this->assertSame(CustomerIssueCode::NO_SPECIFIC_ISSUE, $nonProblem->refresh()->analysis?->primary_issue_code);
        $this->assertNotNull($realProblem->refresh()->analysis);
    }

    public function test_stale_ordinary_one_off_downgrades_to_watching(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'A long wait on one evening.', now()->subDays(70));

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame(0, $group['recent_count']);
        $this->assertFalse($group['serious_one_off']);
        $this->assertSame(CustomerIssueStatus::WATCHING, $group['state'], 'a historical ordinary one-off is not permanently urgent');
    }

    public function test_objectively_serious_single_incident_keeps_needing_attention(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->issue($tenant, $location, CustomerIssueCode::SAFETY, 'Security staff pushed guests.', now()->subDays(70));

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame(0, $group['recent_count'], 'no recent recurrence');
        $this->assertTrue($group['serious_one_off']);
        $this->assertSame(CustomerIssueStatus::NEEDS_ATTENTION, $group['state'], 'serious incidents are never downgraded for low recurrence');
    }

    public function test_act_now_source_keeps_a_single_incident_in_needs_attention(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->issue($tenant, $location, CustomerIssueCode::CLEANLINESS, 'Unsanitary restrooms.', now()->subDays(70), priority: CustomerIssuePriority::ACT_NOW);

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame(0, $group['recent_count']);
        $this->assertTrue($group['serious_one_off'], 'the canonical ACT_NOW priority marks the incident serious');
        $this->assertSame(CustomerIssueStatus::NEEDS_ATTENTION, $group['state']);
    }

    public function test_absence_of_recurrence_alone_never_resolves_a_problem(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'A long wait long ago.', now()->subDays(200));

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame(CustomerIssueStatus::WATCHING, $group['state'], 'silence is not proof the business fixed anything');

        CustomerIssue::query()->where('tenant_id', $tenant->id)->update(['status' => CustomerIssueStatus::RESOLVED]);

        $resolved = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame(CustomerIssueStatus::RESOLVED, $resolved['state'], 'only real workflow truth resolves a problem');
    }

    public function test_group_recommendation_is_grounded_in_the_group_evidence(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $representative = 'Check the wait and queue flow during busy service periods.';
        $representativeTwin = 'Check the wait and queue flow during busy service periods too.';
        $narrow = 'Verify whether the dessert was cold.';

        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Long wait.', now()->subDays(40), recommendation: $representative);
        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Long wait.', now()->subDays(20), recommendation: $representativeTwin);
        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Long wait.', now()->subDay(), recommendation: $narrow);

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];
        $recommendation = (string) $group['recommendation'];

        $this->assertContains($recommendation, [$representative, $representativeTwin], 'the recurring problem gets representative guidance');
        $this->assertNotSame($narrow, $recommendation, 'the newest narrow incident does not win by chronology alone');
        $this->assertContains(
            $recommendation,
            [$representative, $representativeTwin, $narrow],
            'the recommendation is one of the group\'s own stored recommendations',
        );
    }

    public function test_single_source_problem_keeps_its_own_recommendation(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $only = 'Arrange an immediate deep clean and add mid-service restroom checks.';
        $this->issue($tenant, $location, CustomerIssueCode::CLEANLINESS, 'Restrooms were unsanitary.', now()->subDay(), recommendation: $only);

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame($only, $group['recommendation']);
    }

    public function test_arbitration_never_mutates_source_rows(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Long wait.', now()->subDays(70));
        $this->issue($tenant, $location, CustomerIssueCode::SAFETY, 'Pushed guests.', now()->subDays(70));

        $before = CustomerIssue::query()->where('tenant_id', $tenant->id)
            ->orderBy('id')->get(['id', 'status', 'updated_at'])->toArray();

        app(CustomerIssueProblemBoard::class)->groups($tenant, $user);

        $after = CustomerIssue::query()->where('tenant_id', $tenant->id)
            ->orderBy('id')->get(['id', 'status', 'updated_at'])->toArray();

        $this->assertSame($before, $after, 'group arbitration is read-only');
    }

    public function test_sidebar_badge_matches_the_board_needs_attention_count(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Current long waits.', now()->subDay());
        $this->issue($tenant, $location, CustomerIssueCode::OTHER, 'Historical one-off.', now()->subDays(70));
        $this->issue($tenant, $location, CustomerIssueCode::NO_SPECIFIC_ISSUE, 'Nothing specific.', now()->subDay());
        $this->act($tenant, $user);

        $counts = app(CustomerIssueProblemBoard::class)->counts($tenant, $user);

        $this->assertSame(1, $counts['needs_attention'], 'non-problems never count');
        $this->assertSame(1, $counts['watching']);
        $this->assertSame('1', CustomerIssues::getNavigationBadge());

        Livewire::test(CustomerIssues::class)->assertOk()->assertSee('Needs attention (1)');
    }

    public function test_dashboard_brief_uses_the_canonical_grouped_truth(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $this->issue($tenant, $location, CustomerIssueCode::OTHER, 'Historical one-off.', now()->subDays(70));

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $watching = collect($brief['watching'])->firstWhere('source_manager', 'Customer Issues');

        $this->assertNull(
            collect($brief['needs_you'])->firstWhere('source_manager', 'Customer Issues'),
            'a stale ordinary one-off no longer asks for the manager on the dashboard',
        );
        $this->assertNotNull($watching);
        $this->assertSame(CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant), $watching['cta_url']);

        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Current long waits.', now()->subDay());

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $needs = collect($brief['needs_you'])->firstWhere('source_manager', 'Customer Issues');

        $this->assertNotNull($needs, 'a current problem still asks for the manager');
        $this->assertSame(
            1,
            $needs['item_count'],
            'the dashboard item counts the problems that put it in this state, not source rows or other states',
        );
        $this->assertSame($watching['item_count'], 1, 'the watching row keeps counting only watched problems');
    }

    public function test_reports_and_staff_tasks_point_at_the_problem_board(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $boardUrl = CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant);

        $this->assertSame($boardUrl, Reports::attentionUrl('customer_issues'));

        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        $alert = ReviewRiskAlert::factory()->create(['review_id' => $review->id]);

        $task = ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'review_risk_alert',
            'source_key' => 'review_risk_alert:'.$alert->id,
        ]);

        $this->assertSame($boardUrl, app(ReputationTaskCanonicalSource::class)->canonicalUrl($task));
    }

    public function test_grouping_still_creates_no_staff_tasks_and_leaks_no_other_tenant(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        [$otherTenant, $otherUser, $otherLocation] = $this->fixture();

        $this->issue($otherTenant, $otherLocation, CustomerIssueCode::WAIT_TIME, 'Foreign complaint.', now()->subDay());

        $tasksBefore = ReputationTask::query()->count();
        $groups = app(CustomerIssueProblemBoard::class)->groups($tenant, $user);

        $this->assertSame([], $groups);
        $this->assertSame(1, count(app(CustomerIssueProblemBoard::class)->groups($otherTenant, $otherUser)));
        $this->assertSame($tasksBefore, ReputationTask::query()->count(), 'arbitration creates no staff tasks');
    }

    public function test_render_makes_no_ai_or_provider_call(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Long waits.', now()->subDay());
        $this->act($tenant, $user);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(CustomerIssues::class)->assertOk();
        app(DashboardOrchestrationService::class)->brief($tenant, $user);

        Http::assertNothingSent();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test Rooftop']);

        return [$tenant, $user, $location];
    }

    private function issue(
        Tenant $tenant,
        Location $location,
        string $code,
        string $summary,
        Carbon $occurredAt,
        string $status = CustomerIssueStatus::NEEDS_ATTENTION,
        string $priority = CustomerIssuePriority::NEEDS_ATTENTION,
        string $recommendation = 'Check staffing and order flow during the affected periods.',
    ): CustomerIssue {
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => $occurredAt,
        ]);

        $analysis = CustomerIssueAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'primary_issue_code' => $code,
            'primary_issue' => $summary,
            'what_happened' => $summary,
            'priority' => $priority,
            'recommended_next_step' => $recommendation,
            'contract_valid' => true,
            'analyzed_at' => $occurredAt,
            'review_occurred_at' => $occurredAt,
        ]);

        return CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_id' => $analysis->id,
            'status' => $status,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
