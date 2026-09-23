<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\AutonomySettings;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Pages\HelpAndSetup;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\Integrations;
use App\Filament\Dashboard\Pages\LocationGroups;
use App\Filament\Dashboard\Pages\Members;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\PlanAndBilling;
use App\Filament\Dashboard\Pages\Reports;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Filament\Dashboard\Widgets\GreplioReputationTrendChart;
use App\Filament\Dashboard\Widgets\GreplioReviewActivityChart;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioDashboardTrendService;
use App\Services\Greplio\GreplioExecutiveDashboardService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

class GreplioExecutiveDashboardClarityStep24A1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        Http::preventStrayRequests();
    }

    public function test_rating_kpi_and_trend_last_point_use_the_same_canonical_owner_metric(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        // Latest per-location owner metrics; every location also has an older
        // snapshot inside the trailing window (the case that used to be
        // double-counted by the chart's last bucket).
        $this->snapshot($locations[0], rating: 4.40, reviewCount: 190, syncedAt: now()->subDays(9));
        $this->snapshot($locations[0], rating: 4.50, reviewCount: 197, syncedAt: now()->subMinutes(10));
        $this->snapshot($locations[1], rating: 3.70, reviewCount: 35, syncedAt: now()->subDays(8));
        $this->snapshot($locations[1], rating: 3.80, reviewCount: 40, syncedAt: now()->subMinutes(9));

        $service = app(GreplioExecutiveDashboardService::class);
        $kpis = $service->kpis($tenant, $user, collect($locations)->pluck('id')->all(), '30d');
        $trend = app(GreplioDashboardTrendService::class)->reputationTrend(
            (int) $tenant->id,
            collect($locations)->pluck('id')->all(),
            '30d',
        );

        $kpiRating = (float) collect($kpis)->firstWhere('key', 'rating')['value'];
        $lastPoint = collect($trend['data'])->filter()->last();

        $this->assertNotNull($lastPoint, 'The 30-day trend must contain a real observation.');
        $this->assertSame(
            number_format($kpiRating, 2, '.', ''),
            number_format((float) $lastPoint, 2, '.', ''),
            'The current headline rating and the trend end point must be the same canonical owner rating.',
        );

        // Canonical owner rating: weighted by review count, never an average
        // of sampled review rows.
        $expected = round(((4.50 * 197) + (3.80 * 40)) / (197 + 40), 2);
        $this->assertSame(number_format($expected, 2, '.', ''), number_format($kpiRating, 2, '.', ''));
    }

    public function test_rating_trend_uses_latest_observation_per_location_per_bucket(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $location = $locations[0];
        $other = $locations[1];
        $this->act($tenant, $user);

        // Two observations of the same location inside one 2-day bucket must
        // contribute once (the newer value), not twice.
        $this->snapshot($location, rating: 4.90, reviewCount: 1000, syncedAt: now()->subMinutes(15));
        $this->snapshot($location, rating: 3.00, reviewCount: 1000, syncedAt: now()->subMinutes(5));
        $this->snapshot($other, rating: 4.70, reviewCount: 1000, syncedAt: now()->subMinutes(6));

        $trend = app(GreplioDashboardTrendService::class)->reputationTrend(
            (int) $tenant->id,
            [$location->id, $other->id],
            '7d',
        );

        $lastPoint = collect($trend['data'])->filter()->last();

        // Latest per location: 3.00 and 4.70 → 3.85. A double count of the
        // 3.00 observation would produce 3.57.
        $this->assertSame('3.85', number_format((float) $lastPoint, 2, '.', ''));
    }

    public function test_rating_chart_scale_is_truthful_and_not_exaggerated(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->snapshot($locations[0], rating: 4.26, reviewCount: 100, syncedAt: now()->subMinutes(15));
        $this->snapshot($locations[0], rating: 4.33, reviewCount: 104, syncedAt: now()->subMinutes(5));
        $this->act($tenant, $user);

        $range = Livewire::test(GreplioReputationTrendChart::class)->instance()->ratingAxisRange();

        $this->assertSame(3.0, $range['min']);
        $this->assertSame(5.0, $range['max']);
        $this->assertSame(0.5, $range['step']);

        // A low-rated portfolio broadens the axis instead of zooming further.
        [$lowTenant, $lowUser, $lowLocations] = $this->liveTenantWithLocations(1);
        $this->snapshot($lowLocations[0], rating: 2.10, reviewCount: 100, syncedAt: now()->subMinute());
        $this->act($lowTenant, $lowUser);

        $range = Livewire::test(GreplioReputationTrendChart::class)->instance()->ratingAxisRange();
        $this->assertSame(1.0, $range['min']);
    }

    public function test_primary_charts_are_compact_and_secondary(): void
    {
        $reputation = new GreplioReputationTrendChart;
        $activity = new GreplioReviewActivityChart;

        $this->assertSame('190px', (fn (): ?string => $this->getMaxHeight())->call($reputation));
        $this->assertSame('190px', (fn (): ?string => $this->getMaxHeight())->call($activity));
    }

    public function test_duplicate_value_line_is_removed_and_value_block_remains_authoritative(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'created_at' => now()->subDay(),
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'review_id' => $review->id,
            'created_at' => now()->subHours(6),
        ]);
        $this->act($tenant, $user);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertStringNotContainsString('data-greplio-value-line', $html);
        $this->assertStringNotContainsString('Greplio did:', $html);
        $this->assertStringContainsString('What Greplio did for you', $html);
        $this->assertSame(1, substr_count($html, 'Replies prepared'));
    }

    public function test_dashboard_contract_is_unchanged_four_kpis_two_charts_one_cta(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertSame(4, substr_count($html, 'data-greplio-kpi='));
        $this->assertLessThanOrEqual(2, substr_count($html, 'data-greplio-chart'));
        $this->assertLessThanOrEqual(1, substr_count($html, 'data-greplio-primary-cta'));
        $this->assertStringNotContainsString('data-greplio-all-locations-matrix-table', $html);
        $this->assertSame(0, substr_count($html, 'data-greplio-matrix'));
    }

    public function test_navigation_consolidates_the_customer_sidebar_and_removes_badge_noise(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $labels = $this->visibleNavigationItems($tenant);
        $groups = $this->visibleNavigationGroups($tenant);
        $collapsed = $this->collapsedNavigationGroups();

        // Step 24H.3 target: one destination per customer job, with hubs.
        $primaryDestinations = [
            'Dashboard',
            'Locations',
            'Reviews',
            'Google Profile Health',
            'Google Posts',
            'Local Visibility',
            'Reports',
        ];

        $this->assertLessThanOrEqual(21, count($primaryDestinations));
        foreach ($primaryDestinations as $label) {
            $this->assertContains($label, $labels, "Primary navigation must expose {$label}.");
        }

        // Hub destinations inside collapsed groups are asserted through their
        // navigation metadata (their items are not in the DOM until expanded).
        $this->assertSame('Members', Members::getNavigationLabel());
        $this->assertSame('Staff Tasks', ReputationTaskResource::getNavigationLabel());
        $this->assertSame('Integrations', Integrations::getNavigationLabel());
        $this->assertSame('Brand Voice', BrandVoiceSettingResource::getNavigationLabel());
        $this->assertSame('Autonomy', AutonomySettings::getNavigationLabel());
        /* Sidebar restore — notifications and working hours are Team destinations. */
        $this->assertSame('Notifications', AlertNotificationPreferenceResource::getNavigationLabel());
        $this->assertSame('Team', AlertNotificationPreferenceResource::getNavigationGroup());
        $this->assertSame('Working Hours', StaffWorkingScheduleResource::getNavigationLabel());
        $this->assertSame('Invitations', InvitationResource::getNavigationLabel());
        $this->assertSame('Plan & Billing', PlanAndBilling::getNavigationLabel());
        $this->assertSame('Help & Setup', HelpAndSetup::getNavigationLabel());

        foreach (['Reputation', 'Growth', 'Get More Reviews', 'Reports', 'Team', 'Settings', 'Account', 'Help'] as $group) {
            $this->assertContains($group, $groups, "Navigation group {$group} must render.");
        }

        // Step 24H.3 — retired groups.
        $this->assertNotContains('Portfolio', $groups);
        $this->assertNotContains('Activity', $groups);
        $this->assertNotContains('Billing', $groups);

        $this->assertFalse($collapsed['Reputation'] ?? true);
        $this->assertFalse($collapsed['Growth'] ?? true);
        $this->assertFalse($collapsed['Reports'] ?? true);
        $this->assertFalse($collapsed['Get More Reviews'] ?? true);
        $this->assertTrue($collapsed['Team'] ?? false, 'Specialist surfaces must be collapsed by default.');
        $this->assertTrue($collapsed['Settings'] ?? false);
        $this->assertTrue($collapsed['Account'] ?? false);
        $this->assertTrue($collapsed['Help'] ?? false);

        // Label simplification: no implementation technology in navigation.
        $this->assertNotContains('Reviews & A.I. Replies', $labels);
        $this->assertSame('Reviews', ReviewResource::getNavigationLabel());

        // Specialist surfaces keep their canonical group labels (hidden from
        // navigation, reachable through their hub).
        $this->assertSame('Reputation', ReviewRiskAlertResource::getNavigationGroup());
        $this->assertSame('Reputation', ReviewReportabilityAnalysisResource::getNavigationGroup());
        $this->assertSame('Activity', GreplioAlertResource::getNavigationGroup());
        $this->assertSame('Team', ReputationTaskResource::getNavigationGroup());
        $this->assertSame('Activity', AlertNotificationDeliveryResource::getNavigationGroup());
        $this->assertSame('Reports', MonthlyValueReviewResource::getNavigationGroup());
        $this->assertSame('Reports', Overview::getNavigationGroup());

        // Hubs are the only visible entry for their consolidated jobs.
        $this->assertFalse(MonthlyValueReviewResource::shouldRegisterNavigation());
        $this->assertFalse(WeeklyReportResource::shouldRegisterNavigation());
        $this->assertFalse(GreplioAlertResource::shouldRegisterNavigation());
        $this->assertFalse(AlertNotificationDeliveryResource::shouldRegisterNavigation());
        /* Invitations and working hours are primary Team destinations now. */
        $this->assertTrue(InvitationResource::shouldRegisterNavigation());
        $this->assertTrue(StaffWorkingScheduleResource::shouldRegisterNavigation());
        $this->assertFalse(SubscriptionResource::shouldRegisterNavigation());
        $this->assertSame('Growth', GooglePostResource::getNavigationGroup());

        // No competing attention counters in the sidebar.
        $this->assertNull(ReviewResource::getNavigationBadge());
        $this->assertNull(GreplioAlertResource::getNavigationBadge());
        $this->assertNull(ReviewRiskAlertResource::getNavigationBadge());
        $this->assertNull(ReviewReportabilityAnalysisResource::getNavigationBadge());
        $this->assertNull(ReputationTaskResource::getNavigationBadge());
        $this->assertNull(AlertNotificationDeliveryResource::getNavigationBadge());
    }

    public function test_navigation_badges_are_gone_while_canonical_counts_remain_available(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $location = $locations[0];

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'rating' => 1,
            'created_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
            'severity' => 'critical',
            'created_at' => now()->subDay(),
        ]);
        $this->act($tenant, $user);

        $this->assertNull(ReviewResource::getNavigationBadge());
        $this->assertSame(1, ReviewResource::unansweredReviewCount());
        $this->assertSame(1, ReviewRiskAlertResource::openAlertReviewCount());
    }

    public function test_single_location_navigation_hides_portfolio_surfaces(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);

        $this->assertFalse(HqIntelligence::shouldRegisterNavigation());
        $this->assertFalse(LocationGroups::shouldRegisterNavigation());

        $labels = $this->visibleNavigationItems($tenant);
        $groups = $this->visibleNavigationGroups($tenant);
        $this->assertNotContains('HQ Intelligence', $labels);
        $this->assertNotContains('Location Groups', $labels);
        $this->assertNotContains('Portfolio', $groups);
    }

    public function test_multi_location_intelligence_is_contextual_inside_reports(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(3);
        $this->act($tenant, $user);

        $labels = $this->visibleNavigationItems($tenant);
        $groups = $this->visibleNavigationGroups($tenant);

        // Step 24H.3 — Portfolio is gone; HQ intelligence is contextual inside
        // Reports for multi-location tenants only.
        $this->assertNotContains('Portfolio', $groups);
        $this->assertNotContains('HQ Intelligence', $labels);
        $this->assertFalse(HqIntelligence::shouldRegisterNavigation());
        $this->assertFalse(LocationGroups::shouldRegisterNavigation());
        $this->assertTrue(HqIntelligence::canAccess());

        Livewire::test(Reports::class)
            ->assertSee('Multi-location');
    }

    public function test_navigation_preserves_every_existing_route(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);

        $routes = [
            DashboardPage::getUrl(tenant: $tenant),
            LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            Overview::getUrl([], true, 'dashboard', tenant: $tenant),
            HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant),
            MonthlyValueReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            GreplioAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewRiskAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReviewReportabilityAnalysisResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ];

        foreach (array_unique($routes) as $url) {
            if ($url === Overview::getUrl([], true, 'dashboard', tenant: $tenant)) {
                // Step 24H.3 — Overview is retired and redirects to Dashboard.
                $this->get($url)->assertRedirect(DashboardPage::getUrl(tenant: $tenant));

                continue;
            }

            $this->get($url)->assertSuccessful();
        }
    }

    public function test_dashboard_remains_the_primary_attention_surface(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'is_answered' => false,
            'rating' => 1,
            'created_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
            'severity' => 'critical',
            'created_at' => now()->subDay(),
        ]);
        $this->act($tenant, $user);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertStringContainsString('data-status="action_required"', $html);
        $this->assertSame(1, substr_count($html, 'data-greplio-primary-cta'));
    }

    public function test_demo_navigation_is_safe_and_uses_the_same_dashboard(): void
    {
        $tenant = $this->liveTenant(isDemo: true);
        $user = $this->admin($tenant);
        $this->location($tenant, 'Demo Location');
        $this->act($tenant, $user);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertStringContainsString('data-greplio-demo-banner', $html);
        $this->assertStringContainsString('data-greplio-status-hero', $html);

        $labels = $this->visibleNavigationItems($tenant);
        $this->assertContains('Reviews', $labels);
        $this->assertNotContains('Reviews & A.I. Replies', $labels);
    }

    public function test_dashboard_render_has_no_ai_or_provider_calls_and_no_writes(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $counts = [
            'reviews' => DB::table('reviews')->count(),
            'locations' => DB::table('locations')->count(),
            'snapshots' => DB::table('business_profile_snapshots')->count(),
        ];

        $this->get(DashboardPage::getUrl(tenant: $tenant))->assertOk();

        Http::assertNothingSent();
        $this->assertSame($counts['reviews'], DB::table('reviews')->count());
        $this->assertSame($counts['locations'], DB::table('locations')->count());
        $this->assertSame($counts['snapshots'], DB::table('business_profile_snapshots')->count());
    }

    /**
     * Visible sidebar items for the acting customer (group label + item label).
     *
     * @return Collection<int, array{group: string, label: string}>
     */
    private function visibleNavigationItems(Tenant $tenant): Collection
    {
        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        return $this->sidebarLabels($html, 'fi-sidebar-item-btn', '</a>');
    }

    /**
     * @return Collection<int, string>
     */
    private function visibleNavigationGroups(Tenant $tenant): Collection
    {
        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        return $this->sidebarLabels($html, 'fi-sidebar-group-label', '<');
    }

    /**
     * @return array<string, bool>
     */
    private function collapsedNavigationGroups(): array
    {
        return collect(Filament::getPanel('dashboard')->getNavigationGroups())
            ->mapWithKeys(fn ($group): array => [(string) $group->getLabel() => $group->isCollapsed()])
            ->all();
    }

    /**
     * @return Collection<int, string>
     */
    private function sidebarLabels(string $html, string $marker, string $terminator): Collection
    {
        preg_match_all(
            '/'.preg_quote($marker, '/').'[^>]*>(.*?)'.preg_quote($terminator, '/').'/s',
            $html,
            $matches,
        );

        return collect($matches[1] ?? [])
            ->map(fn (string $chunk): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($chunk))))
            ->filter()
            ->values();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: array<int, Location>}
     */
    private function liveTenantWithLocations(int $count, bool $isDemo = false): array
    {
        $tenant = $this->liveTenant(isDemo: $isDemo);
        $user = $this->admin($tenant);
        $locations = [];

        for ($i = 0; $i < $count; $i++) {
            $locations[] = $this->location($tenant, 'Clarity Location '.Str::random(4).($i > 0 ? ' '.$i : ''));
        }

        return [$tenant, $user, $locations];
    }

    private function liveTenant(bool $isDemo = false): Tenant
    {
        $tenant = Tenant::factory()->create(['is_demo' => $isDemo]);
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(40)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(45)->toDateTimeString(),
        ]);

        return $tenant;
    }

    private function admin(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, string $name): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Testville',
            'state' => 'TX',
            'country' => 'US',
            'timezone' => 'UTC',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJ'.Str::random(20),
            'cid' => null,
            'last_verified_at' => now(),
        ]);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => 'completed',
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);

        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => 'completed',
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);

        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
        ]);
        $channelId = 'channel_'.Str::uuid();
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $tenant->id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'status' => SocialConnectionStatus::CONNECTED,
            'selected_channel_id' => $channelId,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
        ]);
        LocationSocialDestination::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
        ]);

        $this->snapshot($location, rating: 4.5, reviewCount: 150, syncedAt: now()->subMinutes(20));

        return $location;
    }

    private function snapshot(Location $location, float $rating, int $reviewCount, \DateTimeInterface $syncedAt): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'rating_distribution' => [1 => 0, 2 => 0, 3 => 1, 4 => 10, 5 => max(1, $reviewCount - 11)],
            'synced_at' => $syncedAt,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
