<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ActionsModule;
use App\Filament\Dashboard\Pages\LocationsProfiles;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\ReportsModule;
use App\Filament\Dashboard\Pages\ReviewGrowth;
use App\Filament\Dashboard\Pages\ReviewsModule;
use App\Filament\Dashboard\Pages\SettingsModule;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Teams\TeamResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use ReflectionProperty;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GreplioModuleNavigationTest extends FeatureTest
{
    public function test_normal_tenant_owner_sees_module_sidebar_without_old_resource_groups_or_technical_labels(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertSame($this->expectedModuleSidebarLabels(), $this->sidebarNavigationLabels());

        $this->get(Overview::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Command Center')
            ->assertSee('Reviews')
            ->assertSee('Review Growth')
            ->assertSee('Locations &amp; Profiles', false)
            ->assertSee('Actions')
            ->assertSee('Reports')
            ->assertSee('Settings')
            ->assertDontSee('Start Here')
            ->assertDontSee('Reputation Overview')
            ->assertDontSee('Review Management')
            ->assertDontSee('Google Profiles &amp; Locations', false)
            ->assertDontSee('Growth Assets')
            ->assertDontSee('Operations')
            ->assertDontSee('Team Management')
            ->assertDontSee('Review Syncs')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('Advanced Monitoring Settings')
            ->assertDontSee('Business Profile Snapshots')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('Provider Tasks')
            ->assertDontSee('Debug Tools');
    }

    public function test_module_hubs_render_contextual_links_to_existing_routes(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewsModule::class)
            ->assertSee('All Reviews')
            ->assertSee('Needs Reply')
            ->assertSee('Risk Alerts')
            ->assertSee('AI Reply Drafts')
            ->assertSee('Reportable Reviews')
            ->assertDontSee('Average Google rating')
            ->assertDontSee('Reviews over time')
            ->assertDontSee('Review Syncs');

        Livewire::test(ReviewGrowth::class)
            ->assertSee('QR Review Assets')
            ->assertSee('Review Requests')
            ->assertSee('Review Request Templates')
            ->assertSee('Review Request Recipients')
            ->assertSee('Sending Settings')
            ->assertSee('Performance')
            ->assertSee('honest feedback')
            ->assertSee('Informational')
            ->assertDontSee('Active QR assets')
            ->assertDontSee('QR scan tracking appears after QR assets are used.');

        Livewire::test(LocationsProfiles::class)
            ->assertSee('Locations')
            ->assertSee('Google Profiles')
            ->assertSee('Profile Health')
            ->assertSee('SEO Suggestions')
            ->assertSee('Growth Plans');

        Livewire::test(ActionsModule::class)
            ->assertSee('Staff Tasks')
            ->assertSee('Alerts')
            ->assertSee('Notifications');

        Livewire::test(ReportsModule::class)
            ->assertSee('HQ Reports')
            ->assertSee('Location Scorecards');

        Livewire::test(SettingsModule::class)
            ->assertSee('Team &amp; Access', false)
            ->assertSee('Brand Voice')
            ->assertSee('AI Replies')
            ->assertSee('Industry Setup')
            ->assertSee('Notification Preferences')
            ->assertSee('Billing')
            ->assertSee('Help')
            ->assertDontSee('Advanced')
            ->assertDontSee('Review Syncs')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('Business Profile Snapshots');
    }

    public function test_detailed_resources_are_hidden_from_navigation_but_direct_routes_still_work_for_normal_resources(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        foreach ($this->hiddenResources() as $resource) {
            $this->assertFalse($this->shouldRegisterNavigation($resource), $resource);
        }

        $this->get(ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(BusinessProfileSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(BusinessProfileSnapshotResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
    }

    public function test_normal_tenant_owner_cannot_directly_access_advanced_monitoring_settings(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        try {
            $this->get(LocationMonitoringSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant));
            $this->fail('Advanced Monitoring Settings route was accessible to a normal tenant owner.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_billing_team_and_advanced_access_keep_existing_gates(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertTrue(SubscriptionResource::canAccess());
        $this->assertTrue(OrderResource::canAccess());
        $this->assertTrue(TransactionResource::canAccess());
        $this->assertSame((bool) config('app.teams_enabled', false), TeamResource::canAccess());
        $this->assertTrue(ReviewRequestCampaignResource::canAccess());

        $appAdmin = $this->createUser($tenant, TenancyPermissionConstants::ownerPermissions(), ['is_admin' => true]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $appAdmin, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($appAdmin, $tenant);

        $this->assertSame($this->expectedModuleSidebarLabels(), $this->sidebarNavigationLabels());

        Livewire::test(SettingsModule::class)
            ->assertSee('Advanced')
            ->assertSee('Advanced Monitoring Settings')
            ->assertSee('Review Syncs')
            ->assertSee('Profile Syncs')
            ->assertSee('Business Profile Snapshots');

        $this->get(LocationMonitoringSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
    }

    public function test_debug_gate_preserves_advanced_monitoring_direct_route_access(): void
    {
        Http::preventStrayRequests();
        config()->set('services.dataforseo.debug', true);

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertSame($this->expectedModuleSidebarLabels(), $this->sidebarNavigationLabels());

        Livewire::test(SettingsModule::class)
            ->assertSee('Advanced')
            ->assertSee('Advanced Monitoring Settings');

        $this->get(LocationMonitoringSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
    }

    public function test_location_scoped_users_keep_scoped_access_under_module_navigation(): void
    {
        $tenant = $this->createTenant();
        $visible = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
            'user_id' => $user->id,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame([$visible->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($hidden->id, LocationResource::getEloquentQuery()->pluck('id')->all());
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantOwner(): array
    {
        $tenant = $this->createTenant();
        $owner = $this->createUser($tenant, TenancyPermissionConstants::ownerPermissions(), ['is_admin' => false]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $owner, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $owner];
    }

    /**
     * @return array<int, class-string>
     */
    private function hiddenResources(): array
    {
        return [
            BusinessProfileSnapshotResource::class,
            BusinessProfileSyncRunResource::class,
            ReviewResource::class,
            ReviewSyncRunResource::class,
            ReviewReplyDraftResource::class,
            ReviewRiskAlertResource::class,
            ReviewReportabilityAnalysisResource::class,
            ReviewRequestAssetResource::class,
            ReviewRequestCampaignResource::class,
            LocationResource::class,
            LocationSeoSuggestionResource::class,
            LocationGrowthPlanResource::class,
            ReputationTaskResource::class,
            GreplioAlertResource::class,
            WeeklyReportResource::class,
            BrandVoiceSettingResource::class,
            AiReplySettingResource::class,
            LocationMonitoringSettingResource::class,
        ];
    }

    private function shouldRegisterNavigation(string $resource): bool
    {
        $property = new ReflectionProperty($resource, 'shouldRegisterNavigation');
        $property->setAccessible(true);

        return (bool) $property->getValue();
    }

    /**
     * @return array<int, string>
     */
    private function sidebarNavigationLabels(): array
    {
        return collect(Filament::getCurrentPanel()->getNavigation())
            ->flatMap(fn ($group) => collect($group->getItems())->map(fn ($item): string => $item->getLabel()))
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function expectedModuleSidebarLabels(): array
    {
        return [
            'Command Center',
            'Reviews',
            'Review Growth',
            'Locations & Profiles',
            'Actions',
            'Reports',
            'Settings',
        ];
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
