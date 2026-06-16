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
            ->assertSee('Finish setting up Greplio')
            ->assertSee('Setup progress: 0 of 6 complete / 0%')
            ->assertSee('Next step: Connect Google Business Profile')
            ->assertSee('Connect Google Business Profile')
            ->assertSee('Confirm location details')
            ->assertSee('Choose industry')
            ->assertSee('Set brand voice')
            ->assertSee('Create QR review assets')
            ->assertSee('Configure review requests and team setup');
    }

    public function test_dashboard_widget_updates_progress(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('Finish setting up Greplio')
            ->assertSee('Setup progress: 1 of 6 complete / 17%')
            ->assertSee('17%');
    }

    public function test_dashboard_widget_is_hidden_for_restricted_user(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('View reports and trends')
            ->assertDontSee('Connect Google Business Profile');
    }

    public function test_dashboard_onboarding_order_prioritizes_getting_started(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(Overview::class)->html();

        $this->assertLessThan(strpos($html, 'data-what-needs-attention'), strpos($html, 'data-greplio-getting-started-full-width'));
        $this->assertLessThan(strpos($html, 'data-overview-kpi-cards'), strpos($html, 'data-greplio-getting-started-full-width'));
        $this->assertStringContainsString('data-attention-icon', $html);
        $this->assertStringContainsString('data-greplio-getting-started-full-width', $html);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
