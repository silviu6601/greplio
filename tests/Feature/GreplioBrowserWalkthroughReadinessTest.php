<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ListReviewRequestCampaigns;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Session\Middleware\AuthenticateSession;
use Livewire\Livewire;

class GreplioBrowserWalkthroughReadinessTest extends FeatureTest
{
    public function test_admin_walkthrough_entry_points_resolve(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->actingAsDashboardUser($admin, $tenant);

        foreach ([
            Overview::getUrl([], true, 'dashboard', tenant: $tenant),
            LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRequestSendingSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ] as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_read_only_location_user_has_safe_actions_only(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListLocations::class)
            ->assertActionHidden('checkDataForSeoConnection')
            ->assertTableActionVisible('view', $location)
            ->assertTableActionHidden('edit', $location);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertTableActionHidden('edit', $campaign)
            ->assertTableActionHidden('send', $campaign)
            ->assertTableActionHidden('cancel', $campaign)
            ->assertTableActionHidden('delete', $campaign);
    }

    public function test_review_sync_manager_does_not_see_debug_connection_check_as_primary_action(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListLocations::class)
            ->assertActionHidden('checkDataForSeoConnection');
    }

    public function test_empty_tenant_walkthrough_pages_render(): void
    {
        $this->withoutMiddleware(AuthenticateSession::class);

        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->actingAsDashboardUser($admin, $tenant);

        foreach ([
            Overview::getUrl([], true, 'dashboard', tenant: $tenant),
            LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ] as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_staff_task_skip_action_requires_confirmation(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/ReputationTasks/ReputationTaskResource.php'));

        $this->assertStringContainsString("Action::make('skip')", $source);
        $this->assertStringContainsString('->requiresConfirmation()', $source);
    }

    private function admin(Tenant $tenant): User
    {
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return $admin;
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
