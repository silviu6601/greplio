<?php

namespace Tests\Feature;

use App\Constants\ProfileSyncFrequency;
use App\Constants\ReviewSyncFrequency;
use App\Constants\SubscriptionStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\AdvancedMonitoring;
use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\LocationUserAssignment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantCreationService;
use Filament\Facades\Filament;

class GreplioTenantOwnerDashboardAccessTest extends FeatureTest
{
    public function test_checkout_created_tenant_owner_can_access_core_greplio_modules_without_app_admin_role_or_location_assignment(): void
    {
        $owner = $this->createUser(attributes: ['is_admin' => false]);
        $tenant = app(TenantCreationService::class)->createTenant($owner);
        $this->subscribeTenant($tenant, $owner);

        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertFalse($owner->isAdmin());

        foreach ($this->coreResources() as $resource) {
            $this->assertTrue($resource::canAccess(), $resource);
        }

        $this->assertTrue(AdvancedMonitoring::canAccess());
        $this->assertTrue(BusinessProfileSyncRunResource::canAccess());
        $this->assertTrue(GoogleLiveCheckResource::canAccess());
        $this->assertFalse(BusinessProfileSnapshotResource::shouldRegisterNavigation());
        $this->assertFalse(BusinessProfileSyncRunResource::shouldRegisterNavigation());
        $this->assertFalse(GoogleLiveCheckResource::shouldRegisterNavigation());
        $this->assertTrue(app(LocationAccessService::class)->canViewAllLocations($owner, $tenant));
        $this->assertSame(0, $tenant->locations()->count());
    }

    public function test_advanced_monitoring_settings_are_hidden_and_blocked_for_tenant_users(): void
    {
        $owner = $this->createUser(attributes: ['is_admin' => false]);
        $tenant = app(TenantCreationService::class)->createTenant($owner);
        $this->subscribeTenant($tenant, $owner);

        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertFalse(LocationMonitoringSettingResource::canAccess());
        $this->assertFalse(LocationMonitoringSettingResource::shouldRegisterNavigation());
        $this->withExceptionHandling()
            ->get(LocationMonitoringSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertForbidden();

        $staff = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);
        $this->actingAsDashboardUser($staff, $tenant);

        $this->assertFalse(LocationMonitoringSettingResource::canAccess());
        $this->assertFalse(LocationMonitoringSettingResource::shouldRegisterNavigation());
    }

    public function test_default_monitoring_settings_and_billing_navigation_remain_unchanged(): void
    {
        $settings = new LocationMonitoringSetting;

        $this->assertTrue($settings->reviews_monitoring_enabled);
        $this->assertSame(ReviewSyncFrequency::DAILY, $settings->review_sync_frequency);
        $this->assertTrue($settings->business_profile_monitoring_enabled);
        $this->assertSame(ProfileSyncFrequency::DAILY, $settings->profile_sync_frequency);
        $this->assertSame(10, $settings->review_depth);
        $this->assertTrue($settings->new_review_alerts_enabled);
        $this->assertTrue($settings->alert_on_new_risky_reviews_enabled);
        $this->assertSame(24, $settings->alert_on_unanswered_reviews_after_hours);
        $this->assertSame('Billing', OrderResource::getNavigationGroup());
        $this->assertSame('Orders', OrderResource::getNavigationLabel());
        $this->assertSame('Billing', SubscriptionResource::getNavigationGroup());
        $this->assertSame('Subscriptions', SubscriptionResource::getNavigationLabel());
        $this->assertSame('Billing', TransactionResource::getNavigationGroup());
        $this->assertSame('Payments', TransactionResource::getNavigationLabel());
    }

    public function test_non_owner_location_limited_user_remains_scoped(): void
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

        $this->assertSame([$visible->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertFalse(app(LocationAccessService::class)->canAccessLocation($user, $tenant, $hidden));
    }

    public function test_guest_cannot_access_tenant_dashboard_resource_gate(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));

        $this->assertFalse(LocationResource::canAccess());
    }

    /**
     * @return array<int, class-string>
     */
    private function coreResources(): array
    {
        return [
            Overview::class,
            GreplioDocumentation::class,
            SetupGreplio::class,
            LocationResource::class,
            ReviewResource::class,
            ReviewReplyDraftResource::class,
            ReviewRiskAlertResource::class,
            ReviewRequestCampaignResource::class,
            ReviewRequestAssetResource::class,
            BrandVoiceSettingResource::class,
            AiReplySettingResource::class,
            ReputationTaskResource::class,
            BusinessProfileSnapshotResource::class,
            LocationSeoSuggestionResource::class,
            WeeklyReportResource::class,
            IndustryOnboardingSettingResource::class,
        ];
    }

    private function subscribeTenant($tenant, $user): void
    {
        $product = Product::factory()->create([
            'name' => 'Greplio Starter '.$tenant->id,
            'slug' => 'greplio-starter-'.$tenant->id,
        ]);
        $plan = Plan::factory()->create(['product_id' => $product->id]);
        Subscription::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::ACTIVE->value,
        ]);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
