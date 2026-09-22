<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\AdvancedMonitoring;
use App\Filament\Dashboard\Pages\AutonomySettings;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Pages\GreplioDocumentation;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Filament\Dashboard\Pages\HelpAndSetup;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\Integrations;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Filament\Dashboard\Pages\LocationGroups;
use App\Filament\Dashboard\Pages\Members;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\PlanAndBilling;
use App\Filament\Dashboard\Pages\PlanAndUsage;
use App\Filament\Dashboard\Pages\Reports;
use App\Filament\Dashboard\Pages\SalesDemo;
use App\Filament\Dashboard\Pages\SetupGoLive;
use App\Filament\Dashboard\Pages\SetupGreplio;
use App\Filament\Dashboard\Pages\TrustActivity;
use App\Filament\Dashboard\Pages\Users;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Resources\ReputationSourceLocations\ReputationSourceLocationResource;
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
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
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

        // Step 24H.3 — Overview is retired and redirects to the Dashboard.
        $this->get(Overview::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertRedirect(Dashboard::getUrl(tenant: $tenant));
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
        $this->assertSame('Reputation', ReviewReportabilityAnalysisResource::getNavigationGroup());
        $this->assertSame('Reputation', ReviewRiskAlertResource::getNavigationGroup());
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

    public function test_dashboard_navigation_matches_target_information_architecture(): void
    {
        $expected = [
            'Reputation' => [
                [ReviewResource::class, 'Reviews'],
                [GoogleProfileHealth::class, 'Google Profile Health'],
                [ReviewRiskAlertResource::class, 'Risk Alerts'],
                [ReviewReportabilityAnalysisResource::class, 'Reportable Reviews'],
            ],
            'Growth' => [
                [GooglePostResource::class, 'Google Posts'],
                [LocalVisibility::class, 'Local Visibility'],
                /*
                 * Step 29A — Content Ideas replaced the Suggestions queue as
                 * the customer-facing "what to post next" destination. Ideas &
                 * Sources moved behind Google Posts as "Content sources".
                 */
                [ContentIdeas::class, 'Content Ideas'],
            ],
            'Get More Reviews' => [
                [ReviewRequestCampaignResource::class, 'Review Requests'],
                [ReviewRequestAssetResource::class, 'QR Review Assets'],
            ],
            'Reports' => [
                [Reports::class, 'Overview'],
                [WeeklyReportResource::class, 'Report History'],
            ],
            'Team' => [
                [Members::class, 'Members'],
                [ReputationTaskResource::class, 'Staff Tasks'],
            ],
            'Settings' => [
                [Integrations::class, 'Integrations'],
                [BrandVoiceSettingResource::class, 'Brand Voice'],
                [AutonomySettings::class, 'Autonomy'],
                [AlertNotificationPreferenceResource::class, 'Notification Preferences'],
            ],
            'Account' => [
                [PlanAndBilling::class, 'Plan & Billing'],
            ],
            'Help' => [
                [HelpAndSetup::class, 'Help & Setup'],
            ],
        ];

        $previousSort = 0;
        foreach ($expected as $group => $items) {
            $previousSort = 0;
            foreach ($items as [$class, $label]) {
                $this->assertSame($group, $class::getNavigationGroup(), $class.' navigation group');
                $this->assertSame($label, $class::getNavigationLabel(), $class.' navigation label');
                $sort = $class::getNavigationSort();
                $this->assertGreaterThan($previousSort, $sort, $class.' navigation sort must follow the previous item.');
                $previousSort = $sort;
            }
        }

        $this->assertNull(LocationResource::getNavigationGroup());

        // Step 24H.3 — consolidated jobs are hidden from primary navigation but
        // remain reachable through their hubs and canonical routes.
        $hidden = [
            CustomerSummary::class,
            MonthlyValueReviewResource::class,
            HqIntelligence::class,
            LocationGroups::class,
            GrowthAndIssues::class,
            Overview::class,
            Users::class,
            InvitationResource::class,
            StaffWorkingScheduleResource::class,
            GreplioAlertResource::class,
            TrustActivity::class,
            AlertNotificationDeliveryResource::class,
            CustomerDataConnectionResource::class,
            ReputationSourceLocationResource::class,
            PlanAndUsage::class,
            SubscriptionResource::class,
            TransactionResource::class,
            OrderResource::class,
            SetupGreplio::class,
            GreplioDocumentation::class,
            SalesDemo::class,
            AdvancedMonitoring::class,
            SetupGoLive::class,
            /*
             * Step 29A — the legacy Suggestions queue and the Content sources
             * page are reachable through their hubs (Content Ideas rollback
             * switch and Google Posts → Content sources).
             */
            LocationSeoSuggestionResource::class,
            LocationContentIdeaResource::class,
        ];

        foreach ($hidden as $class) {
            $this->assertFalse(
                $class::shouldRegisterNavigation(),
                $class.' must not be a primary navigation destination after Step24H.3.',
            );
        }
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
            // Step 26B.1 — Customer Issues replaced the customer-facing Risk Alerts list.
            CustomerIssueResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            GreplioAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRequestAssetResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            WeeklyReportResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ContentIdeas::getUrl([], true, 'dashboard', tenant: $tenant),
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
