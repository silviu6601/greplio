<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\LocationsHub;
use App\Filament\Dashboard\Pages\ReportsHub;
use App\Filament\Dashboard\Pages\ReviewGrowthHub;
use App\Filament\Dashboard\Pages\ReviewsHub;
use App\Filament\Dashboard\Pages\SettingsHub;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantCreationService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioNavigationSimplificationTest extends FeatureTest
{
    public function test_tenant_owner_sees_simplified_customer_navigation_entries(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertSame('Command Center', Dashboard::getNavigationLabel());
        $this->assertSame('Reviews', ReviewsHub::getNavigationLabel());
        $this->assertSame('Review Growth', ReviewGrowthHub::getNavigationLabel());
        $this->assertSame('Locations', LocationsHub::getNavigationLabel());
        $this->assertSame('Reports', ReportsHub::getNavigationLabel());
        $this->assertSame('Settings', SettingsHub::getNavigationLabel());

        $this->assertTrue(ReviewsHub::shouldRegisterNavigation());
        $this->assertTrue(ReviewGrowthHub::shouldRegisterNavigation());
        $this->assertTrue(LocationsHub::shouldRegisterNavigation());
        $this->assertTrue(ReportsHub::shouldRegisterNavigation());
        $this->assertFalse(WeeklyReportResource::shouldRegisterNavigation());
        $this->assertTrue(SettingsHub::shouldRegisterNavigation());
    }

    public function test_sync_and_advanced_pages_are_hidden_from_normal_sidebar_but_direct_routes_remain(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertFalse(ReviewSyncRunResource::shouldRegisterNavigation());
        $this->assertFalse(BusinessProfileSyncRunResource::shouldRegisterNavigation());
        $this->assertFalse(LocationMonitoringSettingResource::shouldRegisterNavigation());

        Livewire::test(SettingsHub::class)
            ->assertDontSee('Review Syncs')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('Advanced Monitoring Settings');

        $this->get(ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();
        $this->get(BusinessProfileSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();
        $this->get(LocationMonitoringSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();
    }

    public function test_admin_user_sees_advanced_links_in_settings_hub_when_existing_gates_allow_access(): void
    {
        [$tenant, $admin] = $this->tenantOwner(['is_admin' => true]);
        $this->actingAsDashboardUser($admin, $tenant);

        $this->assertTrue(ReviewSyncRunResource::canAccess());
        $this->assertTrue(BusinessProfileSyncRunResource::canAccess());
        $this->assertTrue(LocationMonitoringSettingResource::canAccess());

        Livewire::test(SettingsHub::class)
            ->assertSee('Advanced')
            ->assertSee('Advanced Monitoring Settings')
            ->assertSee('Review Syncs')
            ->assertSee('Profile Syncs');
    }

    public function test_location_scoped_user_keeps_location_scoping_through_locations_hub(): void
    {
        $tenant = $this->createTenant();
        $visible = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
            'user_id' => $user->id,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(LocationsHub::class)
            ->assertSee('Locations')
            ->assertSee('Location Tasks');

        $this->assertSame([$visible->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertFalse(app(LocationAccessService::class)->canAccessLocation($user, $tenant, $hidden));
    }

    public function test_settings_hub_keeps_billing_team_and_referral_visibility_behind_existing_gates(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        config()->set('app.customer_dashboard.show_orders', true);
        config()->set('app.customer_dashboard.show_subscriptions', true);
        config()->set('app.customer_dashboard.show_transactions', true);
        config()->set('app.teams_enabled', true);
        config()->set('app.can_add_tenant_specific_roles_from_tenant_dashboard', true);
        config()->set('app.referral.enabled', false);

        Livewire::test(SettingsHub::class)
            ->assertSee('Users')
            ->assertSee('Invitations')
            ->assertSee('Teams')
            ->assertSee('Roles')
            ->assertSee('Orders')
            ->assertSee('Subscriptions')
            ->assertSee('Payments')
            ->assertDontSee('My Referrals')
            ->assertDontSee('My Rewards');

        $this->assertTrue(OrderResource::canAccess());
        $this->assertTrue(SubscriptionResource::canAccess());
        $this->assertTrue(TransactionResource::canAccess());

        config()->set('app.referral.enabled', true);

        Livewire::test(SettingsHub::class)
            ->assertSee('My Referrals')
            ->assertSee('My Rewards');
    }

    public function test_existing_dashboard_route_names_are_preserved(): void
    {
        $routeNames = [
            'filament.dashboard.pages.dashboard',
            'filament.dashboard.resources.reviews.index',
            'filament.dashboard.resources.review-sync-runs.index',
            'filament.dashboard.resources.business-profile-sync-runs.index',
            'filament.dashboard.resources.location-monitoring-settings.index',
            'filament.dashboard.resources.orders.index',
            'filament.dashboard.resources.subscriptions.index',
            'filament.dashboard.resources.transactions.index',
            'filament.dashboard.resources.weekly-reports.index',
        ];

        foreach ($routeNames as $routeName) {
            $this->assertTrue(route($routeName, ['tenant' => 'tenant-placeholder']) !== '', $routeName);
        }
    }

    /**
     * @param  array<string, mixed>  $ownerAttributes
     * @return array{0: Tenant, 1: User}
     */
    private function tenantOwner(array $ownerAttributes = []): array
    {
        Http::preventStrayRequests();

        $owner = $this->createUser(attributes: array_merge(['is_admin' => false], $ownerAttributes));
        $tenant = app(TenantCreationService::class)->createTenant($owner);

        return [$tenant, $owner];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
