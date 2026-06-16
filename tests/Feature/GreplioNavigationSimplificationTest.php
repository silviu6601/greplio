<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\AdvancedHub;
use App\Filament\Dashboard\Pages\BillingHub;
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
use App\Filament\Dashboard\Support\DashboardNavigation;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantCreationService;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioNavigationSimplificationTest extends FeatureTest
{
    public function test_tenant_owner_sees_hybrid_customer_sidebar_groups(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);
        $this->enableTeamAndBillingNavigation();

        $this->assertSame([
            'Command Center',
            'Reviews',
            'Alerts & Tasks',
            'Review Growth',
            'Locations',
            'Reports',
            'Team',
            'Settings',
        ], $this->navigationGroupLabels());

        $this->assertSame('Command Center', Dashboard::getNavigationLabel());
        $this->assertSame('Reviews', ReviewsHub::getNavigationLabel());
        $this->assertSame('Review Growth', ReviewGrowthHub::getNavigationLabel());
        $this->assertSame('Locations', LocationsHub::getNavigationLabel());
        $this->assertSame('Reports', ReportsHub::getNavigationLabel());
        $this->assertSame('Settings', SettingsHub::getNavigationLabel());
        $this->assertFalse(WeeklyReportResource::shouldRegisterNavigation());
    }

    public function test_tenant_owner_sees_useful_sidebar_submenus(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);
        $this->enableTeamAndBillingNavigation();

        $this->assertSame([
            'All Reviews',
            'Needs Reply',
            'AI Drafts',
            'Reportable Reviews',
        ], $this->navigationItemLabels('Reviews'));

        $this->assertSame([
            'Alerts',
            'Risk Alerts',
            'Staff Tasks',
            'Notifications',
        ], $this->navigationItemLabels('Alerts & Tasks'));

        $this->assertSame([
            'QR Assets',
            'Review Requests',
            'Templates',
        ], $this->navigationItemLabels('Review Growth'));

        $this->assertSame([
            'All Locations',
            'Google Profiles',
            'SEO Suggestions',
            'Growth Plans',
        ], $this->navigationItemLabels('Locations'));

        $this->assertSame([
            'Users',
            'Invitations',
            'Teams',
            'Roles',
        ], $this->navigationItemLabels('Team'));

        $this->assertSame([
            'Brand Voice',
            'AI Replies',
            'Industry Setup',
            'Notification Preferences',
            'Billing',
            'How Greplio Works',
        ], $this->navigationItemLabels('Settings'));
    }

    public function test_sync_and_advanced_pages_are_hidden_from_normal_sidebar_but_direct_routes_remain_for_allowed_users(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);
        $this->enableTeamAndBillingNavigation();

        $this->assertFalse(ReviewSyncRunResource::shouldRegisterNavigation());
        $this->assertFalse(BusinessProfileSyncRunResource::shouldRegisterNavigation());
        $this->assertFalse(LocationMonitoringSettingResource::shouldRegisterNavigation());
        $this->assertFalse(AdvancedHub::canAccess());

        Livewire::test(SettingsHub::class)
            ->assertDontSee('Review Syncs')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('Advanced Monitoring Settings');

        $this->assertNotContains('Advanced', $this->navigationItemLabels('Settings'));
        $this->assertNotContains('Review Syncs', $this->allNavigationItemLabels());
        $this->assertNotContains('Profile Syncs', $this->allNavigationItemLabels());
        $this->assertNotContains('Advanced Monitoring Settings', $this->allNavigationItemLabels());
        $normalSidebarLabels = implode(' | ', $this->allNavigationItemLabels());

        $this->assertStringNotContainsString('DataForSEO', $normalSidebarLabels);
        $this->assertStringNotContainsString('Sync Runs', $normalSidebarLabels);
        $this->assertStringNotContainsString('Business Profile Snapshots', $normalSidebarLabels);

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
        $this->enableTeamAndBillingNavigation();

        $this->assertTrue(ReviewSyncRunResource::canAccess());
        $this->assertTrue(BusinessProfileSyncRunResource::canAccess());
        $this->assertTrue(LocationMonitoringSettingResource::canAccess());
        $this->assertTrue(AdvancedHub::canAccess());

        Livewire::test(SettingsHub::class)
            ->assertSee('Advanced')
            ->assertSee('Advanced Monitoring Settings')
            ->assertSee('Review Syncs')
            ->assertSee('Profile Syncs');

        Livewire::test(AdvancedHub::class)
            ->assertSee('Advanced Monitoring Settings')
            ->assertSee('Review Syncs')
            ->assertSee('Profile Syncs');

        $this->assertContains('Advanced', $this->navigationItemLabels('Settings'));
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
            ->assertSee('All Locations')
            ->assertDontSee('DataForSEO');

        $this->assertSame([$visible->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertFalse(app(LocationAccessService::class)->canAccessLocation($user, $tenant, $hidden));
    }

    public function test_team_billing_and_notification_destinations_obey_existing_gates(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->enableTeamAndBillingNavigation();

        Livewire::test(SettingsHub::class)
            ->assertDontSee('Users')
            ->assertDontSee('Invitations')
            ->assertDontSee('Teams')
            ->assertDontSee('Roles')
            ->assertSee('Notification Preferences')
            ->assertDontSee('Notifications')
            ->assertSee('Orders')
            ->assertSee('Subscriptions')
            ->assertSee('Payments')
            ->assertDontSee('My Referrals')
            ->assertDontSee('My Rewards');

        Livewire::test(BillingHub::class)
            ->assertSee('Orders')
            ->assertSee('Subscriptions')
            ->assertSee('Payments');

        $this->assertTrue(OrderResource::canAccess());
        $this->assertTrue(SubscriptionResource::canAccess());
        $this->assertTrue(TransactionResource::canAccess());
        $this->assertContains('Billing', $this->navigationItemLabels('Settings'));
        $this->assertContains('Notifications', $this->navigationItemLabels('Alerts & Tasks'));
        $this->assertContains('Notification Preferences', $this->navigationItemLabels('Settings'));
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

    private function enableTeamAndBillingNavigation(): void
    {
        config()->set('app.allow_tenant_invitations', true);
        config()->set('app.customer_dashboard.show_orders', true);
        config()->set('app.customer_dashboard.show_subscriptions', true);
        config()->set('app.customer_dashboard.show_transactions', true);
        config()->set('app.teams_enabled', true);
        config()->set('app.can_add_tenant_specific_roles_from_tenant_dashboard', true);
    }

    /**
     * @return array<int, string>
     */
    private function navigationGroupLabels(): array
    {
        return array_map(
            fn (NavigationGroup $group): string => (string) $group->getLabel(),
            DashboardNavigation::hybridGroups(),
        );
    }

    /**
     * @return array<int, string>
     */
    private function navigationItemLabels(string $groupLabel): array
    {
        foreach (DashboardNavigation::hybridGroups() as $group) {
            if ($group->getLabel() !== $groupLabel) {
                continue;
            }

            return array_map(
                fn (NavigationItem $item): string => $item->getLabel(),
                $group->getItems(),
            );
        }

        return [];
    }

    /**
     * @return array<int, string>
     */
    private function allNavigationItemLabels(): array
    {
        return array_values(array_merge(...array_map(
            fn (NavigationGroup $group): array => array_map(
                fn (NavigationItem $item): string => $item->getLabel(),
                $group->getItems(),
            ),
            DashboardNavigation::hybridGroups(),
        )));
    }
}
