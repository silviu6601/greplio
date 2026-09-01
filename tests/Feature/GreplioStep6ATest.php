<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\Operations\GreplioOperationsActionService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 6A — Review Growth + Issue -> Action -> Outcome V1.
 *
 * The full operating loop: deterministic review-growth signals and durable
 * recurring issues -> prepared internal actions in existing workflows
 * (ReviewRequestCampaign draft / Staff Task) -> like-for-like outcomes and
 * factual proof of value. No sends, no auto-publish, no gating, no fake
 * causation or ROI.
 */
class GreplioStep6ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_growth.enabled', false);
        config()->set('services.greplio.review_growth.ai_copy_enabled', false);
        config()->set('services.greplio.review_growth.default_channel', 'email');
        config()->set('services.greplio.review_growth.low_velocity_threshold', 5);
        config()->set('services.greplio.review_growth.issue_min_current_reviews', 2);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_velocity_signal_computed_correctly(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 8, now()->subDays(5));
        $this->reviews($location, 3, now()->subDays(40));

        $signals = $this->growth()->signals($location);

        $this->assertSame(8, $signals['reviews_last_7d']);
        $this->assertSame(8, $signals['reviews_last_30d']);
        $this->assertSame(3, $signals['previous_30d']);
        $this->assertNotNull($signals['days_since_latest_review']);
    }

    public function test_no_review_history_is_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);

        $decision = $this->growth()->decisionFor($location);

        $this->assertSame(ReviewGrowthManagerDecisionService::STATE_INSUFFICIENT_DATA, $decision['state']);
        $this->assertSame(ReviewGrowthManagerDecisionService::ACTION_NO_ACTION, $decision['action_type']);
    }

    public function test_low_velocity_triggers_campaign_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));

        $decision = $this->growth()->decisionFor($location);

        $this->assertSame(ReviewGrowthManagerDecisionService::STATE_LOW_REVIEW_VELOCITY, $decision['state']);
        $this->assertSame(ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN, $decision['action_type']);
    }

    public function test_healthy_velocity_no_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 12, now()->subDays(5));

        $decision = $this->growth()->decisionFor($location);

        $this->assertSame(ReviewGrowthManagerDecisionService::STATE_CONSISTENT, $decision['state']);
        $this->assertSame(ReviewGrowthManagerDecisionService::ACTION_MONITOR, $decision['action_type']);
    }

    public function test_existing_campaign_suppresses_duplicate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'draft',
        ]);

        $decision = $this->growth()->decisionFor($location);

        $this->assertSame(ReviewGrowthManagerDecisionService::STATE_CAMPAIGN_ACTIVE, $decision['state']);
        $this->assertSame(ReviewGrowthManagerDecisionService::ACTION_MONITOR, $decision['action_type']);
    }

    public function test_campaign_preparation_is_neutral_and_never_sends(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);

        $result = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_PREPARED, $result['status']);
        $this->assertFalse($result['sent']);
        $campaign = ReviewRequestCampaign::query()->findOrFail((int) $result['campaign_id']);
        $this->assertSame('draft', $campaign->status);
        $this->assertSame(0, $campaign->sent_count);
        $message = strtolower((string) $campaign->message_body);
        $this->assertStringContainsString('honest feedback', $message);
        $this->assertStringNotContainsString('5 star', $message);
        $this->assertStringNotContainsString('five star', $message);
        $this->assertStringNotContainsString('incentive', $message);
        $this->assertStringNotContainsString('discount', $message);
        Http::assertNothingSent();
    }

    public function test_campaign_deduplicated_per_location(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);

        $this->campaigns()->prepareFor($tenant, $location, $decision);
        $second = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_ALREADY_PREPARED, $second['status']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_tenant_and_location_isolation_for_growth(): void
    {
        $tenantA = $this->createTenant();
        $locationA = $this->location($tenantA);
        $this->profile($locationA);
        $this->reviews($locationA, 2, now()->subDays(10));
        $tenantB = $this->createTenant();
        $locationB = $this->location($tenantB);
        $this->profile($locationB);
        $this->reviews($locationB, 15, now()->subDays(5));

        $priorityA = $this->growth()->priorityDecision($tenantA, [(int) $locationA->id, (int) $locationB->id]);

        $this->assertSame((int) $locationA->id, $priorityA['location_id']);
        $this->assertSame(0, ReviewRequestCampaign::query()->where('tenant_id', $tenantB->id)->count());
    }

    public function test_recurring_theme_creates_one_durable_issue(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));

        $this->issues()->refresh($tenant);
        $this->issues()->refresh($tenant);

        $issues = BusinessIssue::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->get();
        $this->assertCount(1, $issues);
        $issue = $issues->first();
        $this->assertSame('wait_time', $issue->issue_type);
        $this->assertSame(4, $issue->current_period_count);
        $this->assertSame(2, $issue->previous_period_count);
        $this->assertStringContainsString('last 30 days', $issue->summary);
    }

    public function test_single_random_complaint_does_not_invent_issue(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 1, now()->subDays(5));

        $this->issues()->refresh($tenant);

        $this->assertSame(0, BusinessIssue::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_recurrence_with_previous_window_creates_issue(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'staff', 1, now()->subDays(5));
        $this->themedReviews($location, 'staff', 3, now()->subDays(40));

        $this->issues()->refresh($tenant);

        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('staff', $issue->issue_type);
    }

    public function test_issue_routes_to_existing_staff_task_with_provenance(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));

        $this->issues()->refresh($tenant);

        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $task = ReputationTask::query()->findOrFail((int) $issue->action_resource_id);
        $this->assertSame(ReputationTaskType::INVESTIGATE_RECURRING_ISSUE, $task->task_type);
        $this->assertSame('business_issue', $task->source);
        $this->assertSame('issue:'.$issue->id, $task->source_key);
        $this->assertSame(GreplioOperationsActionService::PREPARED_BY, $task->prepared_by);
        $this->assertSame((int) $issue->id, $task->metadata['issue_id']);
    }

    public function test_duplicate_action_suppressed_on_second_refresh(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));

        $this->issues()->refresh($tenant);
        $this->issues()->refresh($tenant);

        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(1, ReputationTask::query()->where('source_key', 'issue:'.$issue->id)->count());
    }

    public function test_completed_task_does_not_mean_successful_outcome(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);
        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $task = ReputationTask::query()->findOrFail((int) $issue->action_resource_id);
        $task->forceFill(['status' => ReputationTaskStatus::COMPLETED, 'completed_at' => now()])->save();

        $this->issues()->refresh($tenant);
        $issue->refresh();

        $this->assertSame(BusinessIssue::ACTION_COMPLETED, $issue->action_status);
        $this->assertNotSame('success', $issue->outcome_state);
        $this->assertContains($issue->outcome_state, [
            BusinessIssue::OUTCOME_AWAITING_DATA,
            BusinessIssue::OUTCOME_IMPROVING,
            BusinessIssue::OUTCOME_WORSENING,
            BusinessIssue::OUTCOME_NO_CHANGE,
            BusinessIssue::OUTCOME_NOT_RECURRING,
        ]);
    }

    public function test_outcome_signal_improving_like_for_like(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 6, now()->subDays(40));
        $this->issues()->refresh($tenant);
        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $task = ReputationTask::query()->findOrFail((int) $issue->action_resource_id);
        $task->forceFill(['status' => ReputationTaskStatus::COMPLETED, 'completed_at' => now()])->save();
        // Complete the 30-day post-action observation window for a final outcome.
        $issue->update(['action_prepared_at' => now()->subDays(35)]);

        // Post-action window: 1 new mention after the action was prepared.
        $this->themedReviews($location, 'wait_time', 1, now()->addMinutes(1));
        $this->issues()->refresh($tenant);
        $issue->refresh();

        $this->assertSame(BusinessIssue::OUTCOME_IMPROVING, $issue->outcome_state);
        $this->assertSame(6, $issue->baseline_value);
        $this->assertSame(3, $issue->current_value);
    }

    public function test_resolved_issue_retained_and_recurrence_reopens(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);
        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->firstOrFail();
        $issue->forceFill(['status' => BusinessIssue::STATUS_RESOLVED, 'resolved_at' => now()])->save();

        // Recurrence resumes -> reopened, history retained.
        $this->themedReviews($location, 'wait_time', 5, now()->subDays(1));
        $this->issues()->refresh($tenant);
        $issue->refresh();

        $this->assertSame(BusinessIssue::STATUS_OPEN, $issue->status);
        $this->assertNull($issue->resolved_at);
        $this->assertSame(1, BusinessIssue::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_issue_evidence_never_contains_reviewer_pii(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));

        $this->issues()->refresh($tenant);

        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertStringNotContainsString('@', $issue->summary);
        $this->assertStringNotContainsString('John', $issue->summary);
    }

    public function test_proof_of_value_is_factual_without_fake_roi(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);

        $proof = app(GreplioProofOfValueService::class)->summaryFor($tenant);

        $this->assertSame(1, $proof['issues_detected']);
        $this->assertSame(1, $proof['actions_prepared']);
        $this->assertArrayNotHasKey('revenue', $proof);
        $this->assertArrayNotHasKey('roi', $proof);
        $this->assertNull($proof['attributable_reviews']);
        $this->assertTrue($proof['no_attribution_available']);
    }

    public function test_serious_issue_candidate_enters_nba_above_growth(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 10, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 8, now()->subDays(40));
        $this->issues()->refresh($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10)); // low growth velocity too

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('recurring_issue', $nba['winner']['action_type']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED, $nba['winner']['priority_class']);
    }

    public function test_review_growth_stays_growth_class(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        Review::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)
            ->update(['is_answered' => true, 'has_owner_answer' => true]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_growth_approval', $nba['winner']['action_type']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_PURSUE_GROWTH_OPPORTUNITY, $nba['winner']['priority_class']);
    }

    public function test_page_renders_with_zero_calls_and_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $before = BusinessIssue::query()->count();

        $html = (string) $this->get(GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('wait time complaints', strtolower($html));
        $this->assertStringContainsString('Greplio found', $html);
        $this->assertSame($before, BusinessIssue::query()->count());
        Http::assertNothingSent();
    }

    public function test_refresh_unchanged_state_is_zero_ai(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));

        $this->issues()->refresh($tenant);
        $second = $this->issues()->refresh($tenant);

        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame(0, $second['actions_prepared']);
        Http::assertNothingSent();
    }

    private function growth(): ReviewGrowthManagerDecisionService
    {
        return app(ReviewGrowthManagerDecisionService::class);
    }

    private function campaigns(): ReviewGrowthCampaignPreparationService
    {
        return app(ReviewGrowthCampaignPreparationService::class);
    }

    private function issues(): BusinessIssueManagerService
    {
        return app(BusinessIssueManagerService::class);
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

    private function profile(Location $location): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 120,
            'primary_category' => 'Bar',
            'synced_at' => now(),
        ]);
    }

    private function reviews(Location $location, int $count, Carbon $reviewedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 4,
                'reviewed_at' => $reviewedAt->copy()->addMinutes($i),
            ]);
        }
    }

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
}
