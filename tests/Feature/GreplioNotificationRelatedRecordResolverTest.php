<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\ReportLocationScope;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages\ListAlertNotificationDeliveries;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRiskAlert;
use App\Models\WeeklyReport;
use App\Services\Greplio\Notifications\GreplioNotificationRelatedRecordResolver;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class GreplioNotificationRelatedRecordResolverTest extends FeatureTest
{
    public function test_user_can_open_related_task_they_can_access(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->assignLocation($tenant, $location, $user);
        $task = ReputationTask::factory()->create(['location_id' => $location->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'reputation_task_id' => $task->id,
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertSame('reputation_task', $resolved['type']);
        $this->assertNotNull(app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved));
    }

    public function test_user_cannot_open_related_task_from_unassigned_location(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->assignLocation($tenant, $location, $user);
        $task = ReputationTask::factory()->create(['location_id' => $otherLocation->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $otherLocation->id,
            'reputation_task_id' => $task->id,
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertFalse(app(GreplioNotificationRelatedRecordResolver::class)->canViewRelatedRecord($user, $tenant, $resolved));
        $this->assertNull(app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved));
    }

    public function test_admin_can_open_tenant_related_record(): void
    {
        [$tenant, $location, $admin] = $this->tenantLocationUser();
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $task = ReputationTask::factory()->create(['location_id' => $location->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'reputation_task_id' => $task->id,
        ]), $admin);

        $this->actingAsDashboardUser($admin, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertNotNull(app(GreplioNotificationRelatedRecordResolver::class)->urlFor($admin, $tenant, $resolved));
    }

    public function test_cross_tenant_related_record_never_resolves_as_viewable(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        [$foreignTenant, $foreignLocation] = $this->tenantLocation();
        $foreignTask = ReputationTask::factory()->create(['location_id' => $foreignLocation->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'metadata' => [
                'related_type' => 'reputation_task',
                'related_id' => $foreignTask->id,
            ],
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertSame($foreignTenant->id, $resolved['record']->tenant_id);
        $this->assertFalse(app(GreplioNotificationRelatedRecordResolver::class)->canViewRelatedRecord($user, $tenant, $resolved));
    }

    public function test_deleted_or_unknown_related_record_is_unavailable(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'metadata' => [
                'related_type' => 'unknown',
                'related_id' => 999999,
            ],
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame('Unavailable', app(GreplioNotificationRelatedRecordResolver::class)->labelFor($delivery));
    }

    public function test_review_related_record_respects_location_access(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create(['location_id' => $location->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertSame('review', $resolved['type']);
        $url = app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved);

        $this->assertNotNull($url);
        $this->assertStringContainsString('/reviews/'.$review->id, $url);
    }

    public function test_reply_draft_related_record_returns_exact_detail_url_when_accessible(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create(['location_id' => $location->id]);
        $draft = ReviewReplyDraft::factory()->create(['review_id' => $review->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_draft_id' => $draft->id,
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);
        $url = app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved);

        $this->assertSame('review_reply_draft', $resolved['type']);
        $this->assertNotNull($url);
        $this->assertStringContainsString('/review-reply-drafts/'.$draft->id, $url);
    }

    public function test_risk_alert_related_record_returns_exact_detail_url_when_accessible(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create(['location_id' => $location->id]);
        $riskAlert = ReviewRiskAlert::factory()->create(['review_id' => $review->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_risk_alert_id' => $riskAlert->id,
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);
        $url = app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved);

        $this->assertSame('risk_alert', $resolved['type']);
        $this->assertNotNull($url);

        /*
         * Step 26B.1 — an alert notification opens Customer Issues while it owns
         * the customer workflow; the legacy detail URL is the rollback path.
         */
        $this->assertStringContainsString('/customer-issues', $url);

        config()->set('services.greplio.customer_issues.enabled', false);

        $rollbackUrl = app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved);

        $this->assertNotNull($rollbackUrl);
        $this->assertStringContainsString('/review-risk-alerts/'.$riskAlert->id, $rollbackUrl);
    }

    public function test_review_related_record_url_is_hidden_when_inaccessible(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create(['location_id' => $otherLocation->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $otherLocation->id,
            'review_id' => $review->id,
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertSame('review', $resolved['type']);
        $this->assertNull(app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved));
    }

    public function test_deleted_related_record_hides_action(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->assignLocation($tenant, $location, $user);
        $review = Review::factory()->create(['location_id' => $location->id]);
        $reviewId = $review->id;
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'metadata' => [
                'related_type' => 'review',
                'related_id' => $reviewId,
            ],
        ]), $user);
        $review->delete();

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->assertTableActionHidden('openRelated', $delivery)
            ->assertSee('Unavailable');
    }

    public function test_campaign_related_record_respects_location_access(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
        ]);
        $this->assignLocation($tenant, $location, $user);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'metadata' => [
                'related_type' => 'review_request_campaign',
                'related_id' => $campaign->id,
            ],
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertSame('review_request_campaign', $resolved['type']);
        $this->assertNotNull(app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved));
    }

    public function test_hq_report_related_record_respects_report_visibility(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->assignLocation($tenant, $location, $user);
        $report = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'weekly',
            'period_start' => now()->subWeek()->toDateString(),
            'period_end' => now()->toDateString(),
            'location_scope' => ReportLocationScope::SELECTED,
            'location_ids' => [$location->id],
            'summary_text' => 'Weekly summary',
            'metrics' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'metadata' => [
                'related_type' => 'weekly_report',
                'related_id' => $report->id,
            ],
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);
        $resolved = app(GreplioNotificationRelatedRecordResolver::class)->resolve($delivery);

        $this->assertSame('weekly_report', $resolved['type']);
        $this->assertNotNull(app(GreplioNotificationRelatedRecordResolver::class)->urlFor($user, $tenant, $resolved));
    }

    public function test_action_does_not_leak_inaccessible_record_name(): void
    {
        [$tenant, $location, $user] = $this->tenantLocationUser([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->assignLocation($tenant, $location, $user);
        $task = ReputationTask::factory()->create([
            'location_id' => $otherLocation->id,
            'title' => 'Sensitive hidden task',
        ]);
        $delivery = $this->deliveryForAlert(GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $otherLocation->id,
            'reputation_task_id' => $task->id,
        ]), $user);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListAlertNotificationDeliveries::class)
            ->assertTableActionHidden('openRelated', $delivery)
            ->assertDontSee('Sensitive hidden task');
    }

    private function tenantLocationUser(array $permissions = []): array
    {
        [$tenant, $location] = $this->tenantLocation();
        $user = $this->createUser($tenant, $permissions);

        return [$tenant, $location, $user];
    }

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function assignLocation($tenant, Location $location, $user): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    private function deliveryForAlert(GreplioAlert $alert, $user): AlertNotificationDelivery
    {
        return AlertNotificationDelivery::factory()->create([
            'tenant_id' => $alert->tenant_id,
            'greplio_alert_id' => $alert->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::IN_APP,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
