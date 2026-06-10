<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\TenantPermissionService;

class LocationScorecardServiceTest extends FeatureTest
{
    public function test_admin_sees_scorecards_for_all_tenant_locations(): void
    {
        [$tenant, $alpha, $beta] = $this->tenantLocations();
        $admin = $this->tenantUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $scorecards = app(LocationScorecardService::class)->scorecardsForAccessibleLocations($tenant, $admin);

        $this->assertEqualsCanonicalizing([$alpha->id, $beta->id], $scorecards->pluck('location_id')->all());
    }

    public function test_assigned_manager_sees_only_assigned_location_scorecards(): void
    {
        [$tenant, $alpha] = $this->tenantLocations();
        $manager = $this->tenantUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS]);
        $this->assignLocation($tenant, $manager, $alpha);

        $scorecards = app(LocationScorecardService::class)->scorecardsForAccessibleLocations($tenant, $manager);

        $this->assertSame([$alpha->id], $scorecards->pluck('location_id')->all());
    }

    public function test_unassigned_user_sees_no_scorecards(): void
    {
        [$tenant] = $this->tenantLocations();
        $user = $this->tenantUser($tenant);

        $this->assertTrue(app(LocationScorecardService::class)->scorecardsForAccessibleLocations($tenant, $user)->isEmpty());
    }

    public function test_metrics_are_tenant_and_location_scoped(): void
    {
        [$tenant, $alpha] = $this->tenantLocations();
        $otherLocation = Location::factory()->create(['name' => 'Other tenant']);
        $admin = $this->admin($tenant);
        Review::factory()->create(['location_id' => $alpha->id, 'rating' => 5, 'is_answered' => true]);
        Review::factory()->create(['location_id' => $otherLocation->id, 'rating' => 1, 'is_answered' => false]);

        $metrics = app(LocationScorecardService::class)->scorecardForLocation($tenant, $alpha, $admin)['metrics'];

        $this->assertSame(1, $metrics['review_count']);
        $this->assertSame(5.0, $metrics['average_rating']);
        $this->assertSame(0, $metrics['unanswered_reviews']);
    }

    public function test_review_risk_task_growth_profile_and_notification_metrics_are_counted(): void
    {
        [$tenant, $location] = $this->tenantLocations();
        $admin = $this->admin($tenant);
        $review = Review::factory()->create(['location_id' => $location->id, 'rating' => 2, 'is_answered' => false, 'created_at' => now()]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 4, 'is_answered' => true, 'created_at' => now()->subDays(40)]);
        ReviewRiskAlert::factory()->create(['review_id' => $review->id, 'status' => ReviewRiskAlertStatus::OPEN]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id, 'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        ReviewRequestCampaignRecipient::factory()->create(['campaign_id' => $campaign->id, 'status' => ReviewRequestRecipientStatus::SENT, 'sent_at' => now()]);
        ReviewRequestAsset::factory()->create(['location_id' => $location->id]);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id]);
        BusinessProfileSyncRun::factory()->create(['location_id' => $location->id, 'started_at' => now()->subHour(), 'finished_at' => now()]);
        ReputationTask::factory()->create(['location_id' => $location->id, 'status' => ReputationTaskStatus::OPEN]);
        ReputationTask::factory()->create(['location_id' => $location->id, 'status' => ReputationTaskStatus::OPEN, 'due_at' => now()->subDay()]);
        ReputationTask::factory()->create(['location_id' => $location->id, 'metadata' => ['escalated' => true]]);
        ReputationTask::factory()->create(['location_id' => $location->id, 'status' => ReputationTaskStatus::COMPLETED, 'completed_at' => now()]);
        $alert = GreplioAlert::factory()->forLocation($location)->create();
        AlertNotificationDelivery::factory()->create(['greplio_alert_id' => $alert->id, 'status' => AlertNotificationDeliveryStatus::FAILED, 'created_at' => now()]);

        $metrics = app(LocationScorecardService::class)->scorecardForLocation($tenant, $location, $admin)['metrics'];

        $this->assertSame(2, $metrics['review_count']);
        $this->assertSame(1, $metrics['new_reviews_30d']);
        $this->assertSame(1, $metrics['low_rating_reviews_30d']);
        $this->assertSame(1, $metrics['unanswered_reviews']);
        $this->assertSame(1, $metrics['risky_reviews_open']);
        $this->assertSame(1, $metrics['reply_drafts_pending_approval']);
        $this->assertSame(1, $metrics['review_requests_sent_30d']);
        $this->assertTrue($metrics['qr_asset_exists']);
        $this->assertSame(3, $metrics['open_tasks']);
        $this->assertSame(1, $metrics['overdue_tasks']);
        $this->assertSame(1, $metrics['escalated_tasks']);
        $this->assertSame(1, $metrics['completed_tasks_30d']);
        $this->assertSame(1, $metrics['notification_delivery_failures_30d']);
        $this->assertTrue($metrics['profile_identity_connected']);
        $this->assertNotNull($metrics['profile_last_synced_at']);
    }

    public function test_health_score_drops_when_risk_overdue_and_unanswered_counts_rise(): void
    {
        [$tenant, $healthy, $risky] = $this->tenantLocations();
        $admin = $this->admin($tenant);
        ExternalLocationIdentity::factory()->create(['location_id' => $healthy->id]);
        Review::factory()->count(3)->create(['location_id' => $healthy->id, 'rating' => 5, 'is_answered' => true]);
        $badReviews = Review::factory()->count(2)->create(['location_id' => $risky->id, 'rating' => 1, 'is_answered' => false, 'created_at' => now()]);
        $badReviews->each(fn (Review $review): ReviewRiskAlert => ReviewRiskAlert::factory()->create(['review_id' => $review->id, 'status' => ReviewRiskAlertStatus::OPEN]));
        ReputationTask::factory()->count(2)->create([
            'location_id' => $risky->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->subDay(),
            'metadata' => ['escalated' => true],
        ]);

        $service = app(LocationScorecardService::class);
        $healthyScore = $service->scorecardForLocation($tenant, $healthy, $admin)['score'];
        $riskyScore = $service->scorecardForLocation($tenant, $risky, $admin)['score'];

        $this->assertLessThan($healthyScore, $riskyScore);
        $this->assertSame('At Risk', $service->scorecardForLocation($tenant, $risky, $admin)['health_label']);
    }

    public function test_action_url_is_hidden_when_user_lacks_permission(): void
    {
        [$tenant, $location] = $this->tenantLocations();
        $manager = $this->tenantUser($tenant);
        $this->assignLocation($tenant, $manager, $location);

        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($tenant, $location, $manager);

        $this->assertNull($scorecard['action_url']);
    }

    private function admin(Tenant $tenant): User
    {
        $admin = $this->tenantUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return $admin;
    }

    private function tenantUser(Tenant $tenant, array $permissions = []): User
    {
        return $this->createUser($tenant, $permissions);
    }

    private function assignLocation(Tenant $tenant, User $user, Location $location): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: Location}
     */
    private function tenantLocations(): array
    {
        $tenant = $this->createTenant();

        return [
            $tenant,
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Alpha']),
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Beta']),
        ];
    }
}
