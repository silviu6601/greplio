<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssueStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 38A — Customer Issues as a business-problem manager.
 */
class CustomerIssuesStep38aTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_same_problem_at_the_same_location_groups_once_and_keeps_the_source_rows(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        foreach (range(1, 4) as $index) {
            $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Guests describe long waits.', now()->subDays($index));
        }

        $board = app(CustomerIssueProblemBoard::class);
        $groups = $board->groups($tenant, $user);

        $this->assertCount(1, $groups);
        $this->assertSame('Wait time', $groups[0]['problem']);
        $this->assertSame(4, $groups[0]['source_count']);
        $this->assertSame(4, $groups[0]['recent_count']);
        $this->assertSame(4, CustomerIssue::query()->where('tenant_id', $tenant->id)->count(), 'underlying rows are untouched');
    }

    public function test_the_same_problem_at_different_locations_does_not_group_together(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $second = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second Site']);

        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Long waits.', now()->subDay());
        $this->issue($tenant, $second, CustomerIssueCode::WAIT_TIME, 'Long waits.', now()->subDay());

        $groups = app(CustomerIssueProblemBoard::class)->groups($tenant, $user);

        $this->assertCount(2, $groups);
        $this->assertSame('Wait time', $groups[0]['problem']);
        $this->assertNotSame($groups[0]['location_id'], $groups[1]['location_id']);
    }

    public function test_pattern_language_is_deterministic_and_never_claims_causation(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        foreach ([5, 20, 40, 50] as $daysAgo) {
            $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Long waits.', now()->subDays($daysAgo));
        }

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame(2, $group['recent_count']);
        $this->assertSame(2, $group['previous_count']);
        $this->assertSame('Still happening', $group['pattern_label']);
        $this->assertStringNotContainsString('revenue', strtolower((string) json_encode($group)));
        $this->assertStringNotContainsString('getting worse', strtolower((string) json_encode($group)));
    }

    public function test_state_precedence_and_single_recommendation_and_evidence(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $resolved = $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Old wait complaint.', now()->subDays(45), CustomerIssueStatus::RESOLVED);
        $watching = $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Mentioned in passing.', now()->subDays(20), CustomerIssueStatus::WATCHING);
        $needsAttention = $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Guests waited 40 minutes.', now()->subDay(), CustomerIssueStatus::NEEDS_ATTENTION);

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame(CustomerIssueStatus::NEEDS_ATTENTION, $group['state'], 'needs attention wins');
        $this->assertSame(3, $group['source_count']);
        $this->assertNotSame('', $group['recommendation']);
        $this->assertCount(3, $group['evidence']);
        $this->assertSame($needsAttention->review_id, $group['evidence'][0]['review_id'], 'evidence is newest first');
        $this->assertSame(3, count(array_unique([$resolved->id, $watching->id, $needsAttention->id])));
    }

    public function test_board_page_renders_problem_rows_and_no_review_level_primary_ui(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Guests describe long waits.', now()->subDay());
        $this->issue($tenant, $location, CustomerIssueCode::RESERVATION, 'Reservation was lost.', now()->subDays(2));
        $this->act($tenant, $user);

        Livewire::test(CustomerIssues::class)
            ->assertOk()
            ->assertSee('Problem')
            ->assertSee('Wait time')
            ->assertSee('Reservation')
            ->assertSee('Review issue')
            ->assertSee('Needs attention');

        $raw = CustomerIssue::query()->where('tenant_id', $tenant->id)->count();
        $this->assertSame(2, $raw);
        $this->assertLessThanOrEqual($raw, count((new CustomerIssues)->rows()));
    }

    public function test_grouping_creates_no_new_staff_tasks_and_no_cross_tenant_leak(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        [$otherTenant, $otherUser, $otherLocation] = $this->fixture();

        $this->issue($otherTenant, $otherLocation, CustomerIssueCode::WAIT_TIME, 'Foreign wait complaint.', now()->subDay());

        $tasksBefore = ReputationTask::query()->count();

        $groups = app(CustomerIssueProblemBoard::class)->groups($tenant, $user);

        $this->assertSame([], $groups, 'other tenants never leak into the board');
        $this->assertSame($tasksBefore, ReputationTask::query()->count(), 'no new staff tasks are created');
    }

    public function test_profile_health_rows_no_longer_show_unrelated_google_post_copy(): void
    {
        $rowBlade = (string) file_get_contents(resource_path('views/filament/dashboard/profile-health/manager.blade.php'));

        $this->assertStringNotContainsString('post_handoff', $rowBlade);

        [$tenant, $user] = [$this->createTenant(), null];
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->act($tenant, $user);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertDontSee('Greplio already has a post ready');
    }

    public function test_render_makes_no_ai_or_provider_call(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Guests describe long waits.', now()->subDay());
        $this->act($tenant, $user);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(CustomerIssues::class)->assertOk();
        Livewire::test(GoogleProfileHealth::class)->assertOk();

        Http::assertNothingSent();
    }

    public function test_customer_issues_navigation_opens_the_problem_board_not_the_review_table(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Guests describe long waits.', now()->subDay());
        $this->issue($tenant, $location, CustomerIssueCode::RESERVATION, 'Reservation was lost.', now()->subDay());
        $this->act($tenant, $user);

        $boardUrl = CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant);
        $legacyUrl = CustomerIssueResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);

        $this->assertNotSame($boardUrl, $legacyUrl, 'the board page and the review-level history resource are different destinations');
        $this->assertFalse(
            CustomerIssueResource::shouldRegisterNavigation(),
            'the review-level history resource must not own the Customer Issues navigation item',
        );
        $this->assertStringContainsString('/customer-issues', $boardUrl);

        $items = collect(Filament::getPanel('dashboard')->getNavigation())
            ->flatMap(fn ($group) => $group->getItems())
            ->filter(fn ($item): bool => $item->getLabel() === 'Customer Issues');

        $this->assertCount(1, $items, 'exactly one Customer Issues navigation item');
        $this->assertSame($boardUrl, $items->first()->getUrl());
    }

    public function test_problem_drawer_evidence_links_to_the_canonical_review(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $issue = $this->issue($tenant, $location, CustomerIssueCode::WAIT_TIME, 'Guests describe long waits.', now()->subDay());
        $this->act($tenant, $user);

        $reviewUrl = ReviewResource::getUrl('view', ['record' => $issue->review_id], true, 'dashboard', tenant: $tenant);

        $this->get($reviewUrl)->assertSuccessful();

        $group = app(CustomerIssueProblemBoard::class)->groups($tenant, $user)[0];

        $this->assertSame($issue->review_id, $group['evidence'][0]['review_id'], 'evidence carries the canonical review linkage');
        $this->assertSame($reviewUrl, CustomerIssues::reviewUrl($issue->review_id), 'evidence links to the canonical Reviews item');
        $this->assertNull(CustomerIssues::reviewUrl(null), 'no review means no link');

        Livewire::test(CustomerIssues::class)->assertOk()->assertSee('Review issue');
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

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars']);

        return [$tenant, $user, $location];
    }

    private function issue(
        Tenant $tenant,
        Location $location,
        string $code,
        string $summary,
        Carbon $occurredAt,
        string $status = CustomerIssueStatus::NEEDS_ATTENTION,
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
            'recommended_next_step' => 'Check staffing and order flow during the affected periods.',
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
