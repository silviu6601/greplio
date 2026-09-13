<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Widgets\GreplioDashboardKpisWidget;
use App\Filament\Dashboard\Widgets\GreplioReputationTrendChart;
use App\Filament\Dashboard\Widgets\GreplioReviewActivityChart;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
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
use App\Models\WeeklyReport;
use App\Services\Greplio\GreplioDashboardTrendService;
use App\Services\Greplio\GreplioExecutiveDashboardService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

class GreplioExecutiveDashboardStep24ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    public function test_live_dashboard_renders_executive_cockpit_without_legacy_density(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'created_at' => now()->subDays(2),
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'review_id' => $review->id,
            'created_at' => now()->subDay(),
        ]);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));

        $response->assertOk()
            ->assertSee('data-greplio-status-hero', false)
            ->assertSee('data-greplio-kpis', false)
            ->assertSee('data-greplio-work', false)
            ->assertSee('At a glance')
            ->assertSee('Trend period')
            ->assertSee('What Greplio did for you')
            ->assertSee('Google rating trend')
            ->assertSee('Review activity');

        $html = $response->getContent();

        $this->assertSame(4, substr_count($html, 'data-greplio-kpi='));
        // Step 24A.1 — the duplicated "Greplio did:" line above the KPIs was
        // removed; the value block below is authoritative for those facts.
        $this->assertStringNotContainsString('data-greplio-value-line', $html);
        $this->assertStringNotContainsString('data-greplio-all-locations-matrix-table', $html);
        $this->assertStringNotContainsString('data-greplio-location-summary-table', $html);
        $this->assertStringNotContainsString('Since Greplio went live', $html);
        $this->assertStringNotContainsString('Greplio Manager', $html);
    }

    public function test_status_hero_is_action_required_with_exactly_one_primary_cta(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->riskyUnansweredReview($locations[0]);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));
        $html = $response->getContent();

        $response->assertOk()->assertSee('data-status="action_required"', false);
        $this->assertSame(1, substr_count($html, 'data-greplio-primary-cta'));
        $this->assertStringContainsString('Action required', $html);
        $this->assertStringContainsString('Review now', $html);
    }

    public function test_healthy_state_is_calm_and_has_no_primary_cta(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));
        $html = $response->getContent();

        $response->assertOk()
            ->assertSee('data-status="monitoring_normally"', false)
            ->assertSee('Everything important is under control');

        $this->assertSame(0, substr_count($html, 'data-greplio-primary-cta'));
    }

    public function test_operational_connection_problem_outranks_growth_work(): void
    {
        config()->set('greplio.auto_setup_sync_enabled', false);

        $tenant = $this->liveTenant();
        $user = $this->admin($tenant);
        $location = $this->activeLocation($tenant, 'Unconnected Location', verified: false);
        $this->freshSnapshot($location);
        // A normal content approval is waiting, but the connection outranks it.
        $this->postsReady($location);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));

        $response->assertOk()
            ->assertSee('data-status="connection_problem"', false)
            ->assertSee('Google connection needs attention')
            ->assertSee('Fix Google connection');

        $this->assertSame(1, substr_count($response->getContent(), 'data-greplio-primary-cta'));
    }

    public function test_owner_rating_kpi_uses_business_profile_snapshot_not_review_rows(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        $location = $locations[0];

        // Owner metric: 4.90 from 500 reviews. Review rows are a partial sample
        // (one 1-star row) and must never be averaged into the rating.
        $this->freshSnapshot($location, rating: 4.90, reviewCount: 500);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'created_at' => now()->subDay(),
        ]);
        $this->act($tenant, $user);

        $report = app(GreplioExecutiveDashboardService::class)->kpis($tenant, $user, [$location->id], '30d');

        $this->assertSame('4.90', $report[0]['value']);
        $this->assertSame('Google rating', $report[0]['label']);
    }

    public function test_headline_kpis_are_capped_at_four_for_multi_location(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(3);
        $this->act($tenant, $user);

        $kpis = app(GreplioExecutiveDashboardService::class)->kpis($tenant, $user, collect($locations)->pluck('id')->all(), '30d');

        $this->assertCount(4, $kpis);
        $this->assertSame(['rating', 'new_reviews', 'low_star', 'monitoring'], collect($kpis)->pluck('key')->all());
        $this->assertSame('3 / 3', $kpis[3]['value']);
    }

    public function test_low_star_kpi_and_observed_activity_follow_the_selected_period(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        $location = $locations[0];

        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 5, 'created_at' => now()->subDays(3)]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 2, 'created_at' => now()->subDays(10)]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 1, 'created_at' => now()->subDays(60)]);
        // Owner totals for the growth card (Step 24A.2.1 semantics).
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.5,
            'review_count' => 100,
            'synced_at' => now()->subDays(40),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.5,
            'review_count' => 103,
            'synced_at' => now()->subMinutes(5),
        ]);
        $this->act($tenant, $user);

        $service = app(GreplioExecutiveDashboardService::class);
        $seven = $service->kpis($tenant, $user, [$location->id], '7d');
        $thirty = $service->kpis($tenant, $user, [$location->id], '30d');
        $ninety = $service->kpis($tenant, $user, [$location->id], '90d');

        $this->assertSame('0', collect($seven)->firstWhere('key', 'low_star')['value']);
        $this->assertSame('1', collect($thirty)->firstWhere('key', 'low_star')['value']);
        $this->assertSame('2', collect($ninety)->firstWhere('key', 'low_star')['value']);

        // Owner-total growth card: absolute delta + percentage for the period.
        $this->assertSame('+3', collect($seven)->firstWhere('key', 'new_reviews')['value']);
        $this->assertStringContainsString('+3.0%', collect($seven)->firstWhere('key', 'new_reviews')['context']);
        $this->assertSame('Total review growth', collect($seven)->firstWhere('key', 'new_reviews')['label']);

        // Observed activity stays in the review activity trend.
        $activity = app(GreplioDashboardTrendService::class)->reviewActivity((int) $tenant->id, [$location->id], '90d');
        $this->assertSame(3, $activity['total_count']);
        $this->assertSame(2, $activity['low_star_count']);
    }

    public function test_trend_period_defaults_to_thirty_days_and_offers_seven_ninety(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);

        $this->assertSame('30d', GreplioDashboardTrendService::DEFAULT_PERIOD);

        Livewire::test(GreplioDashboardKpisWidget::class)
            ->assertSet('trendPeriod', '30d')
            ->set('trendPeriod', '7d')
            ->assertDispatched('greplio-trend-period-changed', period: '7d')
            ->set('trendPeriod', '90d')
            ->assertDispatched('greplio-trend-period-changed', period: '90d');
    }

    public function test_charts_listen_to_the_period_selector_and_use_at_most_two_datasets(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        $location = $locations[0];
        $this->freshSnapshot($location, rating: 4.4, reviewCount: 100, syncedAt: now()->subDays(20));
        $this->freshSnapshot($location, rating: 4.6, reviewCount: 104, syncedAt: now()->subDays(10));
        $this->freshSnapshot($location, rating: 4.7, reviewCount: 108, syncedAt: now()->subDay());
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 5, 'created_at' => now()->subDays(5)]);
        $this->act($tenant, $user);

        $reputation = Livewire::test(GreplioReputationTrendChart::class)
            ->call('syncTrendPeriod', '90d');
        $activity = Livewire::test(GreplioReviewActivityChart::class)
            ->call('syncTrendPeriod', '7d');

        $this->assertSame('90d', $reputation->instance()->trendPeriod);
        $this->assertSame('7d', $activity->instance()->trendPeriod);
        $this->assertTrue($reputation->instance()->series()['has_history']);
        $activitySeries = $activity->instance()->series();
        $this->assertSame(count($activitySeries['labels']), count($activitySeries['total']));
        $this->assertSame(count($activitySeries['labels']), count($activitySeries['low_star']));
        $this->assertSame(1, count($reputation->instance()->series()['data']) > 0 ? 1 : 0);
    }

    public function test_reputation_trend_is_honest_when_history_is_insufficient(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        $this->act($tenant, $user);

        $series = app(GreplioDashboardTrendService::class)->reputationTrend(
            (int) $tenant->id,
            [$locations[0]->id],
            '30d',
        );

        $this->assertFalse($series['has_history']);
        $this->assertSame(1, $series['observations']);
    }

    public function test_needs_you_section_is_not_affected_by_the_trend_period(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->riskyUnansweredReview($locations[0]);
        $this->act($tenant, $user);

        $service = app(GreplioExecutiveDashboardService::class);
        $seven = $service->status($tenant, $user, [$locations[0]->id], '7d');
        $ninety = $service->status($tenant, $user, [$locations[0]->id], '90d');

        $this->assertSame('action_required', $seven['key']);
        $this->assertSame('action_required', $ninety['key']);
    }

    public function test_work_block_is_labelled_with_the_selected_period_and_does_not_mix_lifetime_counts(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        $location = $locations[0];
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);

        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'created_at' => now()->subDays(2),
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id])->id,
            'created_at' => now()->subDays(60),
        ]);
        $this->act($tenant, $user);

        $service = app(GreplioExecutiveDashboardService::class);
        $seven = $service->valueBlock($tenant, $user, [$location->id], '7d');
        $ninety = $service->valueBlock($tenant, $user, [$location->id], '90d');

        $this->assertSame('Last 7 days', $seven['period_label']);
        $this->assertSame(1, collect($seven['items'])->firstWhere('key', 'reply_drafts')['value']);
        $this->assertSame(2, collect($ninety['items'])->firstWhere('key', 'reply_drafts')['value']);
    }

    public function test_multi_location_attention_block_is_capped_and_uses_manager_evidence(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(4);
        $this->riskyUnansweredReview($locations[0]);
        $this->riskyUnansweredReview($locations[1]);
        $this->riskyUnansweredReview($locations[2]);
        $this->act($tenant, $user);

        $attention = app(GreplioExecutiveDashboardService::class)->attention(
            $tenant,
            $user,
            collect($locations)->pluck('id')->all(),
            '30d',
        );

        $this->assertFalse($attention['is_single_location']);
        $this->assertLessThanOrEqual(3, count($attention['rows']));
        $this->assertNotEmpty($attention['rows']);
        $this->assertStringContainsString('data-greplio-work', $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent());
    }

    public function test_single_location_dashboard_avoids_portfolio_jargon_and_adapts_the_monitoring_kpi(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));
        $html = $response->getContent();

        $response->assertOk()
            ->assertSee('Signals to look at')
            ->assertSee('Last Google sync')
            ->assertDontSee('Locations needing attention')
            ->assertDontSee('Compare locations');

        $this->assertStringNotContainsString('1 / 1', $html);
    }

    public function test_monthly_review_entry_is_compact_and_falls_back_to_the_summary(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1, healthy: true);
        WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'monthly_value_review',
            'period_start' => now()->startOfMonth()->subMonth()->toDateString(),
            'period_end' => now()->startOfMonth()->subDay()->toDateString(),
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Step 24A monthly review fixture.',
            'metrics' => [],
            'recommended_actions' => [],
            'location_ids' => [$locations[0]->id],
            'facts' => ['period_label' => 'August 2026'],
            'generated_at' => now(),
            'status' => 'current',
            'ai_used' => false,
        ]);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));

        $response->assertOk()
            ->assertSee('data-greplio-report-entry', false)
            ->assertSee('Your August 2026 Greplio review is ready')
            ->assertSee('Open review');
    }

    public function test_activation_customer_still_sees_the_setup_experience(): void
    {
        $tenant = Tenant::factory()->create(['go_live_state' => GreplioGoLiveState::NOT_STARTED]);
        $user = $this->admin($tenant);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));
        $html = $response->getContent();

        $response->assertOk();
        $this->assertStringNotContainsString('data-greplio-status-hero', $html);
        $this->assertStringNotContainsString('data-greplio-kpis', $html);
    }

    public function test_demo_tenant_uses_the_same_cockpit_with_the_sample_label(): void
    {
        $tenant = $this->liveTenant(isDemo: true);
        $user = $this->admin($tenant);
        $this->activeLocation($tenant, 'Demo Location', verified: true);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));

        $response->assertOk()
            ->assertSee('data-greplio-demo-banner', false)
            ->assertSee('data-greplio-status-hero', false)
            ->assertSee('Sample data only');
    }

    public function test_dashboard_render_makes_no_ai_or_provider_calls_and_no_writes(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $counts = [
            'reviews' => DB::table('reviews')->count(),
            'locations' => DB::table('locations')->count(),
            'drafts' => DB::table('review_reply_drafts')->count(),
        ];

        $this->get(DashboardPage::getUrl(tenant: $tenant))->assertOk();

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        $this->assertSame($counts['reviews'], DB::table('reviews')->count());
        $this->assertSame($counts['locations'], DB::table('locations')->count());
        $this->assertSame($counts['drafts'], DB::table('review_reply_drafts')->count());
    }

    public function test_detailed_analytics_are_absent_from_home_but_available_on_overview(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $home = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertStringNotContainsString('data-greplio-all-locations-matrix-table', $home);

        $overview = $this->get(Overview::getUrl([], true, 'dashboard', tenant: $tenant));

        $overview->assertOk()
            ->assertSee('data-greplio-all-locations-matrix-table', false)
            ->assertSee('Location summary');
    }

    public function test_dashboard_is_tenant_scoped_and_does_not_leak_other_locations(): void
    {
        [$tenantA, $userA, $locationsA] = $this->liveTenantWithLocations(1, locationName: 'Alpha Visible');
        $this->riskyUnansweredReview($locationsA[0]);

        [$tenantB, , $locationsB] = $this->liveTenantWithLocations(1, locationName: 'Foreign Hidden');
        $this->riskyUnansweredReview($locationsB[0]);

        $this->act($tenantA, $userA);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenantA))->getContent();

        $this->assertStringContainsString('Alpha Visible', $html);
        $this->assertStringNotContainsString('Foreign Hidden', $html);
    }

    public function test_trend_service_buckets_and_sparse_history(): void
    {
        $service = app(GreplioDashboardTrendService::class);

        $this->assertSame(['7d' => 7, '30d' => 30, '90d' => 90], GreplioDashboardTrendService::PERIOD_DAYS);
        $this->assertTrue($service::isValidPeriod('30d'));
        $this->assertFalse($service::isValidPeriod('12m'));
        $this->assertTrue($service::periodStart('7d', CarbonImmutable::parse('2026-09-13 12:00:00'))->isSameDay(CarbonImmutable::parse('2026-09-06')));
    }

    public function test_config_rollback_restores_the_previous_dashboard_capability(): void
    {
        config()->set('services.greplio.executive_dashboard_enabled', false);

        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);

        $response = $this->get(DashboardPage::getUrl(tenant: $tenant));
        $html = $response->getContent();

        $response->assertOk()
            ->assertSee('Greplio Manager')
            ->assertSee('What I found');

        $this->assertStringNotContainsString('data-greplio-status-hero', $html);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: array<int, Location>}
     */
    private function liveTenantWithLocations(int $count, bool $healthy = false, ?string $locationName = null): array
    {
        $tenant = $this->liveTenant();
        $user = $this->admin($tenant);
        $locations = [];

        for ($i = 0; $i < $count; $i++) {
            $name = $locationName ?? 'Dashboard Location '.Str::random(4).($i > 0 ? ' '.$i : '');
            $location = $this->activeLocation($tenant, $name, verified: true);
            $this->freshSnapshot($location, rating: $healthy ? 4.8 : 4.5, reviewCount: $healthy ? 200 : 150);
            $locations[] = $location;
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

    private function activeLocation(Tenant $tenant, string $name, bool $verified): Location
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
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);

        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);

        if ($verified) {
            $this->verifiedGoogleDestination($location);
        }

        return $location;
    }

    private function verifiedGoogleDestination(Location $location): void
    {
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
        ]);
        $channelId = 'channel_'.Str::uuid();
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'status' => SocialConnectionStatus::CONNECTED,
            'selected_channel_id' => $channelId,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
        ]);
        LocationSocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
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
    }

    private function freshSnapshot(Location $location, float $rating = 4.5, int $reviewCount = 150, ?\DateTimeInterface $syncedAt = null): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'rating_distribution' => [1 => 2, 2 => 3, 3 => 10, 4 => 35, 5 => max(5, $reviewCount - 50)],
            'synced_at' => $syncedAt ?? now()->subMinutes(20),
        ]);
    }

    private function riskyUnansweredReview(Location $location): Review
    {
        $review = Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'created_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
            'created_at' => now()->subDay(),
        ]);

        return $review;
    }

    private function postsReady(Location $location): void
    {
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'ready',
            'suggested_post_text' => 'Ready draft.',
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
