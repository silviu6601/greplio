<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Models\BrandVoiceSetting;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Invitation;
use App\Models\Location;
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

        $this->assertCount(7, $items);
        $this->assertFalse($items['first_location']['completed']);
        $this->assertFalse($items['business_profile_identity']['completed']);
        $this->assertSame('Add your first location', $items['first_location']['action_label']);
    }

    public function test_location_identity_or_review_sync_complete_profile_item(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id]);
        ReviewSyncRun::factory()->create(['location_id' => $location->id]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['first_location']['completed']);
        $this->assertTrue($items['business_profile_identity']['completed']);
    }

    public function test_industry_brand_voice_and_review_request_readiness_complete_setup_items(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        IndustryOnboardingSetting::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['industry_setup']['completed']);
        $this->assertTrue($items['brand_voice']['completed']);
        $this->assertTrue($items['review_request_readiness']['completed']);
    }

    public function test_team_invite_completes_optional_team_item(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'invitee@example.test',
        ]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['invite_team_member']['completed']);
    }

    public function test_action_urls_are_hidden_when_user_lacks_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $items = $this->items($tenant, $user);

        $this->assertNull($items['first_location']['action_url']);
        $this->assertNull($items['review_request_readiness']['action_url']);
    }

    public function test_cross_tenant_data_does_not_affect_completion(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        $foreignTenant = $this->createTenant();
        $foreignLocation = Location::factory()->create(['tenant_id' => $foreignTenant->id]);
        ExternalLocationIdentity::factory()->create(['location_id' => $foreignLocation->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $foreignTenant->id]);

        $items = $this->items($tenant, $user);

        $this->assertFalse($items['business_profile_identity']['completed']);
        $this->assertFalse($items['review_request_readiness']['completed']);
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
