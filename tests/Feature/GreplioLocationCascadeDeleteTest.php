<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Models\AiReplySetting;
use App\Models\AlertNotificationDelivery;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationGrowthPlan;
use App\Models\LocationMonitoringSetting;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\ProviderRawPayload;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewAnalysisSource;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestTemplate;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\WeeklyReport;
use App\Policies\LocationPolicy;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;

class GreplioLocationCascadeDeleteTest extends FeatureTest
{
    public function test_deleting_location_removes_location_owned_data_only(): void
    {
        Http::preventStrayRequests();

        [$tenant, $user] = $this->tenantOwner();
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherTenantLocation = Location::factory()->create();

        $owned = $this->createLocationOwnedRecords($location);
        $keptSameTenant = $this->createLocationOwnedRecords($otherLocation);
        $keptOtherTenant = $this->createLocationOwnedRecords($otherTenantLocation);

        BrandVoiceSetting::factory()->create(['tenant_id' => $tenant->id]);
        IndustryOnboardingSetting::factory()->create(['tenant_id' => $tenant->id]);
        AiReplySetting::factory()->create(['tenant_id' => $tenant->id]);
        $weeklyReport = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_start' => now()->startOfWeek()->toDateString(),
            'period_end' => now()->endOfWeek()->toDateString(),
            'summary_text' => 'Tenant-wide report',
            'metrics' => ['location_ids' => [$location->id]],
            'recommended_actions' => [],
            'generated_at' => now(),
        ]);
        $tenantWideAlert = GreplioAlert::factory()->create(['tenant_id' => $tenant->id, 'location_id' => null]);
        $tenantWideDelivery = AlertNotificationDelivery::factory()->create([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $tenantWideAlert->id,
        ]);

        $location->delete();

        foreach ($owned as $model) {
            if ($model instanceof ProviderRawPayload) {
                $this->assertSoftDeleted($model);

                continue;
            }

            $this->assertDatabaseMissing($model->getTable(), ['id' => $model->id]);
        }

        foreach ([...$keptSameTenant, ...$keptOtherTenant] as $model) {
            $this->assertDatabaseHas($model->getTable(), ['id' => $model->id]);
        }

        $this->assertDatabaseMissing('locations', ['id' => $location->id]);
        $this->assertDatabaseHas('locations', ['id' => $otherLocation->id]);
        $this->assertDatabaseHas('locations', ['id' => $otherTenantLocation->id]);
        $this->assertDatabaseHas('weekly_reports', ['id' => $weeklyReport->id]);
        $this->assertDatabaseHas('greplio_alerts', ['id' => $tenantWideAlert->id]);
        $this->assertDatabaseHas('alert_notification_deliveries', ['id' => $tenantWideDelivery->id]);
        $this->assertDatabaseHas('brand_voice_settings', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('industry_onboarding_settings', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('ai_reply_settings', ['tenant_id' => $tenant->id]);
        Http::assertNothingSent();
    }

    public function test_location_scoped_user_cannot_delete_outside_assigned_location(): void
    {
        [$tenant, $user] = $this->tenantOwner();
        $assignedLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $unassignedLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $scopedUser = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS, TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS]);
        $assignedLocation->userAssignments()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $scopedUser->id,
        ]);
        $this->actingAsDashboardUser($scopedUser, $tenant);

        $policy = app(LocationPolicy::class);

        $this->assertTrue($policy->delete($scopedUser, $assignedLocation));
        $this->assertFalse($policy->delete($scopedUser, $unassignedLocation));
        $this->assertDatabaseHas('locations', ['id' => $unassignedLocation->id]);
    }

    /**
     * @return array<int, Model>
     */
    private function createLocationOwnedRecords(Location $location): array
    {
        $review = Review::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]);
        $riskAlert = ReviewRiskAlert::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'review_id' => $review->id]);
        $replyDraft = ReviewReplyDraft::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'review_id' => $review->id, 'review_risk_alert_id' => $riskAlert->id]);
        $reviewSyncRun = ReviewSyncRun::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]);
        $snapshot = BusinessProfileSnapshot::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]);
        $profileSyncRun = BusinessProfileSyncRun::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'business_profile_snapshot_id' => $snapshot->id]);
        $task = ReputationTask::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]);
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'review_risk_alert_id' => $riskAlert->id,
            'review_reply_draft_id' => $replyDraft->id,
            'review_sync_run_id' => $reviewSyncRun->id,
            'business_profile_sync_run_id' => $profileSyncRun->id,
            'business_profile_snapshot_id' => $snapshot->id,
            'reputation_task_id' => $task->id,
        ]);
        $delivery = AlertNotificationDelivery::factory()->create(['tenant_id' => $location->tenant_id, 'greplio_alert_id' => $alert->id]);
        $recipient = ReviewRequestRecipient::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]);
        $campaignRecipient = ReviewRequestCampaignRecipient::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
        ]);

        return [
            $review,
            ReviewAnalysisSource::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'review_id' => $review->id]),
            ReviewAnalysisResult::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'review_id' => $review->id]),
            $riskAlert,
            $replyDraft,
            ReviewReportabilityAnalysis::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id, 'review_id' => $review->id]),
            $reviewSyncRun,
            $snapshot,
            $profileSyncRun,
            LocationMonitoringSetting::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            LocationSeoSnapshot::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            LocationBusinessPost::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            LocationSeoEventOpportunity::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            LocationGrowthPlan::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            LocationSeoSuggestion::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            LocationSeoProviderTask::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            ReviewRequestAsset::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            ReviewRequestTemplate::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            $recipient,
            $campaign,
            $campaignRecipient,
            $task,
            $alert,
            $delivery,
            ExternalLocationIdentity::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
            ProviderRawPayload::factory()->create(['tenant_id' => $location->tenant_id, 'location_id' => $location->id]),
        ];
    }

    private function tenantOwner(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $user];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
