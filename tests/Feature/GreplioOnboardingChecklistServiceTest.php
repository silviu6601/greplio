<?php

namespace Tests\Feature;

use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationPreference;
use App\Models\ExternalLocationIdentity;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class GreplioOnboardingChecklistServiceTest extends FeatureTest
{
    public function test_new_tenant_sees_incomplete_checklist(): void
    {
        [$tenant, $user] = $this->adminTenantUser();

        $items = $this->items($tenant, $user);

        $this->assertCount(11, $items);
        $this->assertFalse($items['first_location']['completed']);
        $this->assertFalse($items['business_profile_identity']['completed']);
    }

    public function test_location_identity_and_review_sync_complete_foundation_items(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id]);
        ReviewSyncRun::factory()->create(['location_id' => $location->id]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['first_location']['completed']);
        $this->assertTrue($items['business_profile_identity']['completed']);
        $this->assertTrue($items['first_review_sync']['completed']);
    }

    public function test_review_request_settings_campaign_and_qr_asset_complete_growth_items(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        ReviewRequestAsset::factory()->create(['location_id' => $location->id]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['review_request_sender']['completed']);
        $this->assertTrue($items['review_request_campaign']['completed']);
        $this->assertTrue($items['qr_review_asset']['completed']);
    }

    public function test_notification_settings_and_preferences_complete_notification_items(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        ReviewRequestSendingSetting::factory()->readyForSlack()->create(['tenant_id' => $tenant->id]);
        AlertNotificationPreference::factory()->create(['tenant_id' => $tenant->id]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['notification_channels']['completed']);
        $this->assertTrue($items['notification_preferences']['completed']);
    }

    public function test_team_invite_location_assignment_and_completed_task_complete_operations_items(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'invitee@example.test',
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
        ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => now(),
        ]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['invite_team_member']['completed']);
        $this->assertTrue($items['assign_locations']['completed']);
        $this->assertTrue($items['first_completed_task']['completed']);
    }

    public function test_action_urls_are_hidden_when_user_lacks_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->actingAsDashboardUser($user, $tenant);

        $items = $this->items($tenant, $user);

        $this->assertNull($items['first_location']['action_url']);
        $this->assertNull($items['review_request_sender']['action_url']);
    }

    public function test_cross_tenant_data_does_not_affect_completion(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        $foreignTenant = $this->createTenant();
        $foreignLocation = Location::factory()->create(['tenant_id' => $foreignTenant->id]);
        ExternalLocationIdentity::factory()->create(['location_id' => $foreignLocation->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $foreignTenant->id]);
        ReputationTask::factory()->create([
            'location_id' => $foreignLocation->id,
            'status' => ReputationTaskStatus::COMPLETED,
        ]);

        $items = $this->items($tenant, $user);

        $this->assertFalse($items['business_profile_identity']['completed']);
        $this->assertFalse($items['review_request_sender']['completed']);
        $this->assertFalse($items['first_completed_task']['completed']);
    }

    private function adminTenantUser(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        return [$tenant, $user];
    }

    private function items($tenant, $user): array
    {
        return collect(app(GreplioOnboardingChecklistService::class)->checklistForTenant($tenant, $user))
            ->keyBy('key')
            ->all();
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
