<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 36A — the Dashboard orchestration contract (read-only audit).
 */
class DashboardStep36aTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_source_managers_map_to_their_canonical_owners(): void
    {
        $this->assertSame('Reviews', DashboardOrchestrationService::CANONICAL_OWNER['reply_ready']);
        $this->assertSame('Customer Issues', DashboardOrchestrationService::CANONICAL_OWNER['customer_issue']);
        $this->assertSame('Google Profile Health', DashboardOrchestrationService::CANONICAL_OWNER['profile_action']);
        $this->assertSame('Google Posts', DashboardOrchestrationService::CANONICAL_OWNER['google_post_ready']);
        $this->assertSame('Review Growth', DashboardOrchestrationService::CANONICAL_OWNER['review_campaign_ready']);
        $this->assertSame('Reports', DashboardOrchestrationService::CANONICAL_OWNER['report']);
    }

    public function test_prepared_work_requires_a_stored_draft_and_needs_you_requires_customer_action(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $this->assertSame([], $brief['ready_for_you'], 'no stored draft means no Ready-for-you row');

        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $ready = $brief['ready_for_you'];

        $this->assertCount(1, $ready);
        $this->assertSame('Reviews', $ready[0]['source_manager']);
        $this->assertTrue($ready[0]['prepared_work_exists']);
        $this->assertFalse($ready[0]['customer_action_required']);

        /* A customer issue is the opposite: a real customer decision is required. */
        $this->customerIssue($tenant, $location, CustomerIssueStatus::NEEDS_ATTENTION);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $needs = collect($brief['needs_you'])->firstWhere('source_manager', 'Customer Issues');

        $this->assertNotNull($needs);
        $this->assertTrue($needs['customer_action_required']);
        $this->assertFalse($needs['prepared_work_exists']);
    }

    public function test_duplicates_collapse_to_one_row_and_other_owners_are_dropped(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        /* Local Visibility recommends a profile fix; Profile Health owns it. */
        $this->localVisibilityDecision($tenant, $location, GreplioLocalVisibilityDecision::FIX_PROFILE);
        $this->profileHealthTask($tenant, $location);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $profileItems = collect(array_merge($brief['needs_you'], $brief['ready_for_you'], $brief['watching']))
            ->where('location_id', $location->id)
            ->filter(fn (array $item): bool => in_array($item['source_manager'], ['Local Visibility'], true));

        $this->assertTrue($profileItems->isEmpty(), 'Local Visibility must not duplicate a Profile Health job');
        $this->assertSame(0, count($brief['duplicates']));

        /* Local Visibility still owns its monitoring decision. */
        $this->localVisibilityDecision($tenant, $location, GreplioLocalVisibilityDecision::NO_ACTION_MONITOR);
        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);

        $this->assertTrue(
            collect($brief['watching'])->contains(fn (array $item): bool => $item['source_manager'] === 'Local Visibility'),
        );
    }

    public function test_priority_classes_are_deterministic_and_ordered(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->profileHealthTask($tenant, $location);
        $this->customerIssue($tenant, $location, CustomerIssueStatus::NEEDS_ATTENTION);

        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id, 'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL]);

        $service = app(DashboardOrchestrationService::class);
        $first = $service->brief($tenant, $user);
        $second = $service->brief($tenant, $user);

        /* Deterministic: the same inputs produce the same order. */
        $this->assertSame(
            array_map(fn (array $item): string => $item['source_id'], $first['needs_you']),
            array_map(fn (array $item): string => $item['source_id'], $second['needs_you']),
        );

        $ranks = array_map(fn (array $item): int => $item['priority_class'], $first['needs_you']);
        $sorted = $ranks;
        sort($sorted);
        $this->assertSame($sorted, $ranks, 'needs-you rows are ordered by priority class');
        $this->assertSame([], $first['duplicates']);
        $this->assertArrayNotHasKey('score', $first['header'], 'no numeric health score');
    }

    public function test_watching_never_becomes_a_fake_action(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->customerIssue($tenant, $location, CustomerIssueStatus::WATCHING);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);

        $this->assertSame([], $brief['needs_you']);
        $this->assertCount(1, $brief['watching']);
        $this->assertFalse($brief['watching'][0]['customer_action_required']);
        $this->assertSame(__('View monitoring'), $brief['watching'][0]['cta_label']);
    }

    public function test_team_assignment_enriches_the_canonical_action_without_duplicating_it(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $member = $this->createUser($tenant, attributes: ['email' => 'writer@example.test']);

        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
            'status' => ReputationTaskStatus::OPEN,
            'title' => 'Review reply draft',
            'source' => 'review_reply_draft',
            'source_key' => 'review-reply-draft:'.$draft->id,
            'assigned_to_user_id' => $member->id,
            'metadata' => ['priority' => 'normal'],
        ]);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $replies = collect($brief['ready_for_you'])->where('source_manager', 'Reviews');

        $this->assertCount(1, $replies, 'the assignment must not create a second dashboard row');
        $this->assertSame($member->name, $replies->first()['assignee']);

        /* Team tasks never appear as their own dashboard source. */
        $this->assertFalse(
            collect(array_merge($brief['needs_you'], $brief['ready_for_you'], $brief['watching']))
                ->contains(fn (array $item): bool => $item['source_manager'] === 'Staff Tasks'),
        );
    }

    public function test_reports_supply_change_and_handled_value_without_creating_pending_actions(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $report = WeeklyReport::query()->create([
            'period_type' => 'customer_weekly',
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Weekly Greplio brief',
            'recommended_actions' => [],
            'generated_at' => now(),
            'tenant_id' => $tenant->id,
            'status' => 'current',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'metrics' => [
                'changes' => ['new_reviews' => 3, 'important_new_reviews' => 1, 'unanswered_new_reviews' => 1],
                'prepared' => ['reply_drafts' => 2, 'replies_completed' => 1, 'issues_resolved' => 0],
            ],
        ]);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);

        $this->assertNotEmpty($brief['what_changed']);
        $this->assertSame(__('Weekly report'), $brief['what_changed'][0]['source']);
        $this->assertNotNull($brief['latest_report']);
        $this->assertTrue(collect($brief['handled'])->contains(fn (array $row): bool => $row['label'] === __('Replies published')));
        $this->assertTrue(collect($brief['handled'])->contains(fn (array $row): bool => $row['label'] === __('Replies prepared')));

        /* Reports never add a pending action row. */
        $this->assertFalse(
            collect(array_merge($brief['needs_you'], $brief['ready_for_you']))->contains(fn (array $item): bool => $item['source_manager'] === 'Reports'),
        );
    }

    public function test_tenant_isolation_and_no_source_mutation(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        [$otherTenant, $otherUser, $otherLocation] = $this->fixture();

        $this->customerIssue($otherTenant, $otherLocation, CustomerIssueStatus::NEEDS_ATTENTION);
        $this->localVisibilityDecision($otherTenant, $otherLocation, GreplioLocalVisibilityDecision::CUSTOMER_INFO_REQUIRED);

        $before = [
            'issues' => CustomerIssue::query()->count(),
            'decisions' => LocalVisibilityActionDecision::query()->count(),
            'tasks' => ReputationTask::query()->count(),
        ];

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);

        $this->assertSame([], $brief['needs_you'], 'another tenant rows never leak into this brief');
        $this->assertSame([], $brief['watching']);

        $this->assertSame($before['issues'], CustomerIssue::query()->count());
        $this->assertSame($before['decisions'], LocalVisibilityActionDecision::query()->count());
        $this->assertSame($before['tasks'], ReputationTask::query()->count());
    }

    public function test_dashboard_render_makes_no_ai_or_provider_call(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->profileHealthTask($tenant, $location);
        $this->act($tenant, $user);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(Dashboard::class)->assertOk();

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

        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        return [$tenant, $user, $location];
    }

    private function customerIssue(Tenant $tenant, Location $location, string $status): CustomerIssue
    {
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);

        $analysis = CustomerIssueAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'primary_issue' => 'Repeated slow service complaints',
            'what_happened' => 'Customers describe long waiting times in recent reviews.',
            'needs_business_action' => $status === CustomerIssueStatus::NEEDS_ATTENTION,
            'contract_valid' => true,
            'analyzed_at' => now(),
        ]);

        return CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_id' => $analysis->id,
            'status' => $status,
        ]);
    }

    private function localVisibilityDecision(Tenant $tenant, Location $location, string $decision): LocalVisibilityActionDecision
    {
        /* One decision per tenant+location; a new decision replaces the previous one. */
        return LocalVisibilityActionDecision::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ], [
            'superseded_at' => null,
            'prompt_version' => 'local-visibility:v1',
            'playbook_version' => 'local-visibility-playbook:v1',
            'context_fingerprint' => hash('sha256', $decision.$location->id),
            'status' => 'ok',
            'decision' => $decision,
            'customer_status' => 'ok',
            'customer_title' => 'Local visibility',
            'customer_reason' => 'Measured local visibility for this location.',
            'generated_at' => now(),
        ]);
    }

    private function profileHealthTask(Tenant $tenant, Location $location): ReputationTask
    {
        return ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'task_type' => ReputationTaskType::UPDATE_GOOGLE_PROFILE,
            'status' => ReputationTaskStatus::OPEN,
            'title' => 'Add contact details to Google profile',
            'source' => 'business_profile_snapshot',
            'source_key' => 'recommended:business_profile:missing_phone',
            'metadata' => ['priority' => 'normal', 'condition' => 'missing_phone'],
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
