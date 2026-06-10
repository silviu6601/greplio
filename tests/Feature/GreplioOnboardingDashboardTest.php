<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Models\Location;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class GreplioOnboardingDashboardTest extends FeatureTest
{
    public function test_dashboard_widget_renders_progress_for_admin(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('Greplio setup')
            ->assertSee('0 of 11 complete')
            ->assertSee('Add first location');
    }

    public function test_dashboard_widget_updates_progress(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('Greplio setup')
            ->assertSee('1 of 11 complete');
    }

    public function test_dashboard_widget_is_hidden_for_restricted_user(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertDontSee('Greplio setup');
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
