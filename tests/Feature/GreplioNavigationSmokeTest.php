<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\AdvancedMonitoring;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class GreplioNavigationSmokeTest extends FeatureTest
{
    public function test_hq_admin_can_access_core_greplio_entry_points(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->actingAsDashboardUser($admin, $tenant);

        foreach ($this->coreIndexUrls($tenant) as $url) {
            $this->get($url)->assertSuccessful();
        }

        $this->get(Overview::getUrl([], true, 'dashboard', tenant: $tenant))->assertSuccessful();
    }

    public function test_review_request_navigation_stays_simplified(): void
    {
        $this->assertFalse($this->shouldRegisterNavigation(ReviewRequestRecipientResource::class));
        $this->assertFalse($this->shouldRegisterNavigation(ReviewRequestTemplateResource::class));
        $this->assertFalse($this->shouldRegisterNavigation(ReviewRequestSendingSettingResource::class));
        $this->assertSame('Review Requests', ReviewRequestCampaignResource::getNavigationLabel());
        $this->assertSame('QR Review Assets', ReviewRequestAssetResource::getNavigationLabel());
    }

    public function test_review_management_navigation_stays_simplified(): void
    {
        $this->assertTrue($this->shouldRegisterNavigation(ReviewResource::class));
        $this->assertTrue($this->shouldRegisterNavigation(ReviewRiskAlertResource::class));
        $this->assertTrue($this->shouldRegisterNavigation(ReviewReportabilityAnalysisResource::class));
        $this->assertFalse($this->shouldRegisterNavigation(ReviewReplyDraftResource::class));

        $navigationLabels = implode(' ', [
            ReviewResource::getNavigationLabel(),
            ReviewRiskAlertResource::getNavigationLabel(),
            ReviewReportabilityAnalysisResource::getNavigationLabel(),
        ]);

        $this->assertStringContainsString('Reviews', $navigationLabels);
        $this->assertStringContainsString('Risk Alerts', $navigationLabels);
        $this->assertStringContainsString('Reportable Reviews', $navigationLabels);
        $this->assertStringNotContainsString('Reply Drafts', $navigationLabels);
    }

    public function test_settings_navigation_uses_brand_voice_and_hides_legacy_reply_settings(): void
    {
        $this->assertTrue($this->shouldRegisterNavigation(BrandVoiceSettingResource::class));
        $this->assertFalse($this->shouldRegisterNavigation(AiReplySettingResource::class));
        $this->assertTrue($this->shouldRegisterNavigation(AlertNotificationPreferenceResource::class));
        $this->assertTrue($this->shouldRegisterNavigation(LocationMonitoringSettingResource::class));
        $this->assertFalse($this->shouldRegisterNavigation(IndustryOnboardingSettingResource::class));

        $navigationLabels = implode(' ', [
            BrandVoiceSettingResource::getNavigationLabel(),
            AlertNotificationPreferenceResource::getNavigationLabel(),
            LocationMonitoringSettingResource::getNavigationLabel(),
            IndustryOnboardingSettingResource::getNavigationLabel(),
        ]);

        $this->assertStringContainsString('Brand Voice', $navigationLabels);
        $this->assertStringContainsString('Notification Preferences', $navigationLabels);
        $this->assertStringContainsString('Advanced Monitoring', $navigationLabels);
        $this->assertStringNotContainsString('Reply Style', $navigationLabels);
        $this->assertStringNotContainsString('AI Draft Rules', $navigationLabels);
        $this->assertStringNotContainsString('AI Replies', $navigationLabels);
        $this->assertStringNotContainsString('Industry Setup', $navigationLabels);
        $this->assertStringNotContainsString('Business Type Defaults', implode(' ', [
            BrandVoiceSettingResource::getNavigationLabel(),
            AlertNotificationPreferenceResource::getNavigationLabel(),
            LocationMonitoringSettingResource::getNavigationLabel(),
        ]));
    }

    public function test_sync_history_navigation_lives_under_advanced_monitoring(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->actingAsDashboardUser($admin, $tenant);

        // Step 24A.1 — one reputation group for the customer-facing workflow;
        // specialist review drill-downs live in the collapsed More group.
        $this->assertSame('Reputation', ReviewResource::getNavigationGroup());
        $this->assertSame('More', ReviewReportabilityAnalysisResource::getNavigationGroup());
        $this->assertSame('More', ReviewRiskAlertResource::getNavigationGroup());
        $this->assertSame('More', ReviewReplyDraftResource::getNavigationGroup());

        $this->assertSame('Settings', AdvancedMonitoring::getNavigationGroup());
        $this->assertSame('Advanced Monitoring', AdvancedMonitoring::getNavigationLabel());
        $this->assertFalse(ReviewSyncRunResource::shouldRegisterNavigation());
        $this->assertSame('Review Import History', ReviewSyncRunResource::getNavigationLabel());
        $this->assertFalse(BusinessProfileSyncRunResource::shouldRegisterNavigation());
        $this->assertSame('Google Profile Data Updates', BusinessProfileSyncRunResource::getNavigationLabel());
        $this->assertFalse(GoogleLiveCheckResource::shouldRegisterNavigation());
        $this->assertSame('Google Live Checks', GoogleLiveCheckResource::getNavigationLabel());

        $navigationLabels = AdvancedMonitoring::getNavigationLabel().ReviewSyncRunResource::getNavigationLabel().BusinessProfileSyncRunResource::getNavigationLabel().GoogleLiveCheckResource::getNavigationLabel();
        $this->assertStringNotContainsString('DataForSEO', $navigationLabels);
        $this->assertStringNotContainsString('Provider', $navigationLabels);
        $this->assertStringNotContainsString('Debug', $navigationLabels);
        $this->assertNotSame('Reputation', ReviewSyncRunResource::getNavigationGroup());
        $this->assertNotSame('Locations', BusinessProfileSyncRunResource::getNavigationGroup());
        $this->assertNotSame('Locations', GoogleLiveCheckResource::getNavigationGroup());

        $this->get(AdvancedMonitoring::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Review Import History')
            ->assertSee('See whether review imports completed and whether new reviews were found.')
            ->assertSee('Google Profile Data Updates')
            ->assertSee('See recent Google profile data imports and public profile changes.')
            ->assertSee('Google Live Checks')
            ->assertSee('View recent live Google data checks and troubleshooting history.');
        $this->get(ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
        $this->get(BusinessProfileSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
        $this->get(GoogleLiveCheckResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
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

    /**
     * @return array<int, string>
     */
    private function coreIndexUrls(Tenant $tenant): array
    {
        return [
            LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewReplyDraftResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRiskAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            GreplioAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRequestAssetResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            WeeklyReportResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ];
    }

    private function shouldRegisterNavigation(string $resource): bool
    {
        $property = new \ReflectionProperty($resource, 'shouldRegisterNavigation');
        $property->setAccessible(true);

        return (bool) $property->getValue();
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
