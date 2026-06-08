<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewRequestFilamentResourceTest extends FeatureTest
{
    public function test_dashboard_panel_discovers_review_request_resources(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));

        $resources = Filament::getCurrentPanel()->getResources();

        $this->assertContains(ReviewRequestCampaignResource::class, $resources);
        $this->assertContains(ReviewRequestTemplateResource::class, $resources);
        $this->assertContains(ReviewRequestRecipientResource::class, $resources);
        $this->assertContains(ReviewRequestSendingSettingResource::class, $resources);
    }

    public function test_resources_require_review_request_permissions(): void
    {
        $tenant = $this->createTenant();
        $userWithoutPermission = $this->createUser($tenant);

        $this->actingAs($userWithoutPermission);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertFalse(ReviewRequestCampaignResource::canAccess());
        $this->assertFalse(ReviewRequestTemplateResource::canAccess());
        $this->assertFalse(ReviewRequestRecipientResource::canAccess());
        $this->assertFalse(ReviewRequestSendingSettingResource::canAccess());

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $this->actingAs($user);

        $this->assertTrue(ReviewRequestCampaignResource::canAccess());
        $this->assertTrue(ReviewRequestTemplateResource::canAccess());
        $this->assertTrue(ReviewRequestRecipientResource::canAccess());
        $this->assertTrue(ReviewRequestSendingSettingResource::canAccess());
    }

    public function test_tenant_admin_role_can_see_review_request_navigation_resources(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        app(TenantPermissionService::class)->assignTenantUserRole(
            $tenant,
            $user,
            TenancyPermissionConstants::ROLE_ADMIN,
        );

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertTrue(ReviewRequestCampaignResource::canAccess());
        $this->assertTrue(ReviewRequestTemplateResource::canAccess());
        $this->assertTrue(ReviewRequestRecipientResource::canAccess());
        $this->assertTrue(ReviewRequestSendingSettingResource::canAccess());
    }
}
