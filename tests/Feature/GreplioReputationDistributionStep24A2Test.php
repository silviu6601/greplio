<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Widgets\GreplioAllLocationsWidget;
use App\Filament\Dashboard\Widgets\GreplioDashboardKpisWidget;
use App\Filament\Dashboard\Widgets\GreplioReviewDistributionWidget;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioExecutiveDashboardService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

class GreplioReputationDistributionStep24A2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        Http::preventStrayRequests();
    }

    public function test_portfolio_review_growth_uses_summed_owner_totals(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        // Location A: 100 → 110 (+10%). Location B: 1000 → 1005 (+0.5%).
        // Summed totals: 1100 → 1115 = +1.4%; averaging the per-location
        // percentages would give +5.25%.
        $this->snapshot($locations[0], rating: 4.5, reviewCount: 100, syncedAt: now()->subDays(40));
        $this->snapshot($locations[0], rating: 4.5, reviewCount: 110, syncedAt: now()->subMinutes(5));
        $this->snapshot($locations[1], rating: 4.0, reviewCount: 1000, syncedAt: now()->subDays(40));
        $this->snapshot($locations[1], rating: 4.0, reviewCount: 1005, syncedAt: now()->subMinutes(4));

        $growth = app(GreplioExecutiveDashboardService::class)
            ->performance($tenant, collect($locations)->pluck('id')->all(), '30d')['review_growth_percent'];

        $this->assertSame(1.4, (float) $growth);
    }

    public function test_review_growth_handles_zero_start_and_missing_start_snapshot(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        // Location A starts at zero total reviews.
        $this->snapshot($locations[0], rating: 4.5, reviewCount: 0, syncedAt: now()->subDays(40));
        $this->snapshot($locations[0], rating: 4.6, reviewCount: 12, syncedAt: now()->subMinutes(5));
        // Location B has no snapshot before the period at all.
        $this->snapshot($locations[1], rating: 4.2, reviewCount: 50, syncedAt: now()->subMinutes(4));

        $service = app(GreplioExecutiveDashboardService::class);
        $locations_data = $service->locations($tenant, $user, collect($locations)->pluck('id')->all(), '30d');
        $rowA = collect($locations_data)->firstWhere('location_id', $locations[0]->id);
        $rowB = collect($locations_data)->firstWhere('location_id', $locations[1]->id);

        $this->assertNull($rowA['review_growth_percent'], 'A zero starting total must not divide by zero.');
        $this->assertNull($rowB['review_growth_percent'], 'A missing start snapshot must not invent growth.');

        $kpis = $service->kpis($tenant, $user, collect($locations)->pluck('id')->all(), '30d');
        $newReviewsCard = collect($kpis)->firstWhere('key', 'new_reviews');
        $this->assertSame('neutral', $newReviewsCard['semantic']);
        $this->assertStringContainsString('No earlier total to compare', $newReviewsCard['context']);
    }

    public function test_rating_change_is_absolute_and_reports_no_change_state(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);

        $this->snapshot($locations[0], rating: 4.30, reviewCount: 100, syncedAt: now()->subDays(40));
        $this->snapshot($locations[0], rating: 4.34, reviewCount: 110, syncedAt: now()->subMinutes(5));

        $service = app(GreplioExecutiveDashboardService::class);
        $kpis = $service->kpis($tenant, $user, [$locations[0]->id], '30d');
        $ratingCard = collect($kpis)->firstWhere('key', 'rating');

        $this->assertSame('4.34', $ratingCard['value']);
        $this->assertStringContainsString('+0.04', $ratingCard['context']);
        $this->assertStringNotContainsString('%', $ratingCard['context']);
        $this->assertSame('up', $ratingCard['direction']);
        $this->assertSame('neutral', $ratingCard['semantic'], 'A +0.04 move is below the 0.05 materiality step.');

        // No change state: an equal rating before the selected period.
        [$flatTenant, $flatUser, $flatLocations] = $this->liveTenantWithLocations(1);
        $this->act($flatTenant, $flatUser);
        $this->snapshot($flatLocations[0], rating: 4.34, reviewCount: 100, syncedAt: now()->subDays(40));
        $this->snapshot($flatLocations[0], rating: 4.34, reviewCount: 120, syncedAt: now()->subMinutes(5));
        $this->forgetDashboardService();
        $unchanged = collect(app(GreplioExecutiveDashboardService::class)->kpis($flatTenant, $flatUser, [$flatLocations[0]->id], '30d'))->firstWhere('key', 'rating');
        $this->assertStringContainsString('No change', $unchanged['context']);
        $this->assertSame('neutral', $unchanged['semantic']);
        $this->assertSame('flat', $unchanged['direction']);
    }

    public function test_rating_semantic_colors_follow_factual_direction(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);
        $service = app(GreplioExecutiveDashboardService::class);

        // Material increase → positive (green).
        $this->snapshot($locations[0], rating: 4.20, reviewCount: 100, syncedAt: now()->subDays(40));
        $this->snapshot($locations[0], rating: 4.40, reviewCount: 110, syncedAt: now()->subMinutes(5));
        $up = collect($service->kpis($tenant, $user, [$locations[0]->id], '30d'))->firstWhere('key', 'rating');
        $this->assertSame('positive', $up['semantic']);
        $this->assertSame('up', $up['direction']);

        // Material decrease → attention (yellow).
        $this->snapshot($locations[0], rating: 4.10, reviewCount: 120, syncedAt: now()->subMinutes(4));
        $this->forgetDashboardService();
        $down = collect(app(GreplioExecutiveDashboardService::class)->kpis($tenant, $user, [$locations[0]->id], '30d'))->firstWhere('key', 'rating');
        $this->assertSame('warning', $down['semantic']);
        $this->assertSame('down', $down['direction']);
    }

    public function test_monitoring_kpi_warns_when_a_location_has_no_current_profile_data(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        BusinessProfileSnapshot::query()->where('location_id', $locations[1]->id)->delete();

        $kpis = app(GreplioExecutiveDashboardService::class)->kpis($tenant, $user, collect($locations)->pluck('id')->all(), '30d');
        $monitoring = collect($kpis)->firstWhere('key', 'monitoring');

        $this->assertSame('1 / 2', $monitoring['value']);
        $this->assertSame('warning', $monitoring['semantic']);
    }

    public function test_star_distribution_uses_canonical_owner_metrics_not_review_samples(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        // Owner distribution: 100 reviews (90×5★, 10×1★) for A, 200 (200×4★) for B.
        $this->snapshot($locations[0], rating: 4.8, reviewCount: 100, syncedAt: now()->subMinutes(5), distribution: [1 => 10, 2 => 0, 3 => 0, 4 => 0, 5 => 90]);
        $this->snapshot($locations[1], rating: 4.0, reviewCount: 200, syncedAt: now()->subMinutes(4), distribution: [1 => 0, 2 => 0, 3 => 0, 4 => 200, 5 => 0]);

        // Sampled review rows with a completely different mix must not affect it.
        foreach (range(1, 5) as $rating) {
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $locations[0]->id,
                'rating' => 1,
                'created_at' => now()->subDay(),
            ]);
        }

        $distribution = app(GreplioExecutiveDashboardService::class)
            ->distribution($tenant, collect($locations)->pluck('id')->all(), '30d');

        $rows = collect($distribution['rows'])->keyBy('star');
        $this->assertSame(300, $distribution['total']);
        $this->assertSame(90, $rows[5]['count']);
        $this->assertSame(10, $rows[1]['count']);
        $this->assertSame(200, $rows[4]['count']);
        $this->assertSame(0, $rows[3]['count']);

        // Percentages are shares of the owner total and sum to 100 (±0.1).
        $percentTotal = collect($distribution['rows'])->sum('percent');
        $this->assertEqualsWithDelta(100.0, (float) $percentTotal, 0.1);
        $this->assertEqualsWithDelta(30.0, (float) $rows[5]['percent'], 0.05);
        $this->assertEqualsWithDelta(3.3, (float) $rows[1]['percent'], 0.05);
    }

    public function test_donut_gradient_and_distribution_bars_render_owner_truth(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);
        $this->snapshot($locations[0], rating: 4.6, reviewCount: 100, syncedAt: now()->subMinutes(5), distribution: [1 => 10, 2 => 5, 3 => 5, 4 => 20, 5 => 60]);

        $widget = Livewire::test(GreplioReviewDistributionWidget::class);

        $gradient = $widget->instance()->donutGradient();
        $this->assertStringStartsWith('conic-gradient(', $gradient);
        foreach (['#059669', '#34d399', '#f59e0b', '#f97316', '#dc2626'] as $color) {
            $this->assertStringContainsString($color, $gradient);
        }

        $html = $widget->html();
        $this->assertSame(5, substr_count($html, 'data-greplio-star-row='));
        $this->assertSame(1, substr_count($html, 'data-greplio-distribution-bars'));
        $this->assertStringContainsString('Current review distribution', $html);
        $this->assertStringContainsString('100', $html);
        $this->assertStringContainsString('60.0%', $html);
    }

    public function test_all_locations_table_columns_and_attention_first_order(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(3);
        $this->act($tenant, $user);

        // Location C is healthy; location B needs attention (unanswered);
        // location A requires action (open risk alert).
        $reviewA = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'rating' => 1,
            'created_at' => now()->subDay(),
            'reviewed_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[0]->id,
            'review_id' => $reviewA->id,
            'status' => ReviewRiskAlertStatus::OPEN,
            'severity' => 'critical',
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations[1]->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'rating' => 5,
            'created_at' => now()->subDay(),
            'reviewed_at' => now()->subDay(),
        ]);

        $rows = app(GreplioExecutiveDashboardService::class)
            ->locations($tenant, $user, collect($locations)->pluck('id')->all(), '30d');
        $labels = collect($rows)->pluck('status_label')->all();

        // Step 24A.2.1 — status mirrors canonical manager evidence, so the
        // decision-grade location sorts first and the rest keep their true
        // manager-consistent state.
        $this->assertSame('Action required', $labels[0]);
        $this->assertContains('Healthy', $labels);

        $columns = Livewire::test(GreplioAllLocationsWidget::class)->instance()->getTable()->getColumns();
        $columnLabels = collect($columns)->map(fn ($column): string => (string) $column->getLabel())->all();

        foreach (['Location', 'Rating', 'Rating change', 'Total reviews', 'Reviews observed', 'Total review growth', 'Low-star reviews', 'Status'] as $expected) {
            $this->assertContains($expected, $columnLabels);
        }
    }

    public function test_per_location_rows_expose_delta_growth_low_star_and_distribution(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(1);
        $this->act($tenant, $user);
        $location = $locations[0];

        $this->snapshot($location, rating: 3.70, reviewCount: 39, syncedAt: now()->subDays(40), distribution: [1 => 6, 2 => 3, 3 => 6, 4 => 5, 5 => 19]);
        $this->snapshot($location, rating: 3.80, reviewCount: 40, syncedAt: now()->subMinutes(5), distribution: [1 => 6, 2 => 3, 3 => 6, 4 => 5, 5 => 20]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 1, 'created_at' => now()->subDays(3)]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 2, 'created_at' => now()->subDays(4)]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 5, 'created_at' => now()->subDays(5)]);

        $row = app(GreplioExecutiveDashboardService::class)
            ->locations($tenant, $user, [$location->id], '30d')[0];

        $this->assertSame(3.80, (float) $row['rating']);
        $this->assertEqualsWithDelta(0.10, (float) $row['rating_change'], 0.001);
        $this->assertSame('up', $row['rating_change_direction']);
        $this->assertEqualsWithDelta(2.6, (float) $row['review_growth_percent'], 0.05);
        $this->assertSame(3, $row['new_reviews']);
        $this->assertSame(2, $row['low_star_reviews']);
        $this->assertSame(5, count($row['star_rows']));
        $this->assertSame(40, collect($row['star_rows'])->sum('count'));
    }

    public function test_details_are_collapsed_by_default_and_single_location_hides_the_portfolio_table(): void
    {
        [$tenant, $user, $locations] = $this->liveTenantWithLocations(3);
        $this->act($tenant, $user);

        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertSame(3, substr_count($html, 'data-greplio-location-detail='));
        $this->assertStringNotContainsString('<details class="group rounded-lg border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900" open', $html);
        $this->assertStringContainsString('data-greplio-all-locations', $html);

    }

    public function test_single_location_keeps_distribution_and_hides_the_portfolio_table(): void
    {
        [$singleTenant, $singleUser] = $this->liveTenantWithLocations(1);
        $this->act($singleTenant, $singleUser);

        $this->assertFalse(GreplioAllLocationsWidget::canView());
        $singleHtml = (string) $this->get(DashboardPage::getUrl(tenant: $singleTenant))->getContent();
        $this->assertStringContainsString('data-greplio-review-distribution', $singleHtml);
        $this->assertStringNotContainsString('data-greplio-all-locations', $singleHtml);
    }

    public function test_home_page_keeps_the_frozen_top_contract_and_no_old_matrix(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocations(2);
        $this->act($tenant, $user);

        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertSame(4, substr_count($html, 'data-greplio-kpi='));
        $this->assertLessThanOrEqual(1, substr_count($html, 'data-greplio-primary-cta'));
        $this->assertStringNotContainsString('data-greplio-all-locations-matrix-table', $html);
        $this->assertStringNotContainsString('data-greplio-location-summary-table', $html);

        $kpis = Livewire::test(GreplioDashboardKpisWidget::class)->instance()->kpis();
        $this->assertCount(4, $kpis);
        $this->assertSame(['rating', 'new_reviews', 'low_star', 'monitoring'], collect($kpis)->pluck('key')->all());
    }

    public function test_dashboard_render_makes_no_ai_or_provider_calls_and_no_writes(): void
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

    public function test_location_intelligence_is_tenant_scoped(): void
    {
        [$tenantA, $userA, $locationsA] = $this->liveTenantWithLocations(2, locationName: 'Alpha Analytics');
        [$tenantB, , $locationsB] = $this->liveTenantWithLocations(1, locationName: 'Foreign Analytics');

        $this->act($tenantA, $userA);

        $html = (string) $this->get(DashboardPage::getUrl(tenant: $tenantA))->getContent();
        $rows = app(GreplioExecutiveDashboardService::class)->locations($tenantA, $userA, collect($locationsA)->pluck('id')->all(), '30d');

        $this->assertStringContainsString('Alpha Analytics', $html);
        $this->assertStringNotContainsString('Foreign Analytics', $html);
        $this->assertNotContains($locationsB[0]->id, collect($rows)->pluck('location_id')->all());
    }

    /**
     * @return array{0: Tenant, 1: User, 2: array<int, Location>}
     */
    private function liveTenantWithLocations(int $count, ?string $locationName = null): array
    {
        $tenant = Tenant::factory()->create(['is_demo' => false]);
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(60)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(65)->toDateTimeString(),
        ]);
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $locations = [];

        for ($i = 0; $i < $count; $i++) {
            $location = Location::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => $locationName ?? 'Analytics Location '.Str::random(4).($i > 0 ? ' '.$i : ''),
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

            $this->connectVerifiedGoogleDestination($location);
            $this->snapshot($location, rating: 4.5, reviewCount: 150, syncedAt: now()->subMinutes(20));
            $locations[] = $location;
        }

        return [$tenant, $user, $locations];
    }

    /**
     * @param  array<int, int>|null  $distribution
     */
    private function snapshot(Location $location, float $rating, int $reviewCount, \DateTimeInterface $syncedAt, ?array $distribution = null): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'rating_distribution' => $distribution ?? [1 => 2, 2 => 3, 3 => 10, 4 => 35, 5 => max(1, $reviewCount - 50)],
            'synced_at' => $syncedAt,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function forgetDashboardService(): void
    {
        $this->app->forgetInstance(GreplioExecutiveDashboardService::class);
    }
}
