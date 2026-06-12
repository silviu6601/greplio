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

        $this->assertCount(8, $items);
        $this->assertFalse($items['google_profile']['completed']);
        $this->assertFalse($items['confirm_location']['completed']);
        $this->assertSame('Connect Google Business Profile', $items['google_profile']['action_label']);
        $this->assertSame('Required', $items['google_profile']['meta']['requirement_label']);
        $this->assertSame('Optional - easy first growth tool', $items['qr_review_assets']['meta']['requirement_label']);
        $this->assertSame('Optional - safe to skip for now', $items['review_request_readiness']['meta']['requirement_label']);
    }

    public function test_location_identity_or_review_sync_complete_profile_item(): void
    {
        [$tenant, $user] = $this->adminTenantUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id]);
        ReviewSyncRun::factory()->create(['location_id' => $location->id]);

        $items = $this->items($tenant, $user);

        $this->assertTrue($items['google_profile']['completed']);
        $this->assertTrue($items['confirm_location']['completed']);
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

        $this->assertNull($items['google_profile']['action_url']);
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

        $this->assertFalse($items['google_profile']['completed']);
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
