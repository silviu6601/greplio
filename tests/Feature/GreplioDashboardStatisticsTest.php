<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Widgets\GreplioStatisticsWidget;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Reporting\PortfolioStatisticsService;
use App\Services\TenantPermissionService;
use DateTimeInterface;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Dashboard statistics — overall Google rating/review totals from the latest
 * profile snapshots, QR scan activity, and period-over-period change, for the
 * portfolio and per location.
 */
class GreplioDashboardStatisticsTest extends FeatureTest
{
    public function test_portfolio_statistics_combine_rating_reviews_and_qr_scan_change(): void
    {
        [$tenant, $user, $locationA, $locationB] = $this->fixture();

        $this->snapshot($tenant, $locationA, rating: 4.5, reviewCount: 100, syncedAt: now()->subDay());
        $this->snapshot($tenant, $locationA, rating: 4.4, reviewCount: 90, syncedAt: now()->subDays(40));
        $this->snapshot($tenant, $locationB, rating: 3.5, reviewCount: 50, syncedAt: now()->subDays(2));
        $this->snapshot($tenant, $locationB, rating: 3.6, reviewCount: 50, syncedAt: now()->subDays(45));

        $assetA = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id]);
        $assetB = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationB->id]);

        $this->scanEvents($tenant, $locationA, $assetA, 8, now()->subDays(3));
        $this->scanEvents($tenant, $locationA, $assetA, 4, now()->subDays(40));
        $this->scanEvents($tenant, $locationB, $assetB, 2, now()->subDays(2));

        Review::factory()->count(6)->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id, 'created_at' => now()->subDays(3), 'reviewed_at' => now()->subDays(3)]);
        Review::factory()->count(3)->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id, 'created_at' => now()->subDays(40), 'reviewed_at' => now()->subDays(40)]);

        $statistics = app(PortfolioStatisticsService::class)->forTenant(
            $tenant,
            [$locationA->id, $locationB->id],
            '30d',
        );

        $kpis = collect($statistics['kpis'])->keyBy('key');

        $this->assertSame('4.17', $kpis['rating']['value']);
        $this->assertSame('+0.06 vs previous period', $kpis['rating']['context']);
        $this->assertSame('150', $kpis['total_reviews']['value']);
        $this->assertSame('+7.1% vs previous period (+10)', $kpis['total_reviews']['context']);
        $this->assertSame('10', $kpis['qr_scans']['value']);
        $this->assertSame('+150.0% vs previous period (+6)', $kpis['qr_scans']['context']);
        $this->assertSame('6', $kpis['new_reviews']['value']);
        $this->assertSame('+100.0% vs previous period (+3)', $kpis['new_reviews']['context']);
    }

    public function test_per_location_rows_expose_qr_scans_and_their_percent_change(): void
    {
        [$tenant, $user, $locationA, $locationB] = $this->fixture();

        $this->snapshot($tenant, $locationA, rating: 4.5, reviewCount: 100, syncedAt: now()->subDay());
        $this->snapshot($tenant, $locationA, rating: 4.5, reviewCount: 90, syncedAt: now()->subDays(40));
        $this->snapshot($tenant, $locationB, rating: 3.9, reviewCount: 40, syncedAt: now()->subDay());

        $assetA = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id]);
        $assetB = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationB->id]);

        $this->scanEvents($tenant, $locationA, $assetA, 20, now()->subDays(3));
        $this->scanEvents($tenant, $locationA, $assetA, 10, now()->subDays(40));
        $this->scanEvents($tenant, $locationB, $assetB, 5, now()->subDays(2));

        $statistics = app(PortfolioStatisticsService::class)->forTenant(
            $tenant,
            [$locationA->id, $locationB->id],
            '30d',
        );

        $rows = collect($statistics['locations'])->keyBy('location_id');

        $this->assertSame(20, $rows[$locationA->id]['qr_scans']);
        $this->assertSame(100.0, $rows[$locationA->id]['qr_scans_percent']);
        $this->assertTrue($rows[$locationA->id]['qr_measured']);
        $this->assertSame(11.1, $rows[$locationA->id]['review_growth_percent']);

        $this->assertSame(5, $rows[$locationB->id]['qr_scans']);
        $this->assertNull($rows[$locationB->id]['qr_scans_percent']);
        $this->assertTrue($rows[$locationB->id]['qr_measured']);
    }

    public function test_zero_baselines_never_produce_an_invented_percentage(): void
    {
        [$tenant, $user, $locationA] = $this->fixture();
        $asset = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id]);

        // previous = 0 and current > 0 → "+N vs previous period", never "+∞%".
        $this->scanEvents($tenant, $locationA, $asset, 5, now()->subDays(2));

        $kpis = $this->kpis($tenant, [$locationA->id], '30d');
        $this->assertSame('+5 vs previous period', $kpis['qr_scans']['context']);

        // Both periods empty → no percentage at all.
        ReviewRequestAssetScanEvent::query()->delete();
        $kpis = $this->kpis($tenant, [$locationA->id], '30d');
        $this->assertSame('No change vs previous period', $kpis['qr_scans']['context']);
    }

    public function test_dropping_to_zero_shows_the_previous_baseline(): void
    {
        [$tenant, $user, $locationA] = $this->fixture();
        $asset = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id]);

        $this->scanEvents($tenant, $locationA, $asset, 3, now()->subDays(40));

        $kpis = $this->kpis($tenant, [$locationA->id], '30d');

        $this->assertSame('0', $kpis['qr_scans']['value']);
        $this->assertSame('0 · 3 in previous period', $kpis['qr_scans']['context']);
        $this->assertSame('neutral', $kpis['qr_scans']['semantic']);
    }

    public function test_qr_scans_report_not_measured_when_no_review_qr_asset_exists(): void
    {
        [$tenant, $user, $locationA] = $this->fixture();

        $kpis = $this->kpis($tenant, [$locationA->id], '30d');
        $statistics = app(PortfolioStatisticsService::class)->forTenant($tenant, [$locationA->id], '30d');

        $this->assertSame('—', $kpis['qr_scans']['value']);
        $this->assertSame('Not measured — no review QR codes yet', $kpis['qr_scans']['context']);
        $this->assertFalse($statistics['qr_measured']);
        $this->assertFalse($statistics['locations'][0]['qr_measured']);
    }

    public function test_dashboard_shows_a_compact_snapshot_with_details_behind_one_action(): void
    {
        [$tenant, $user, $locationA, $locationB] = $this->fixture();
        $this->activateTenantForDashboard($tenant, $locationA);
        $this->act($tenant, $user);

        Http::fake();

        $widgets = array_map(
            fn (mixed $widget): string => is_string($widget) ? $widget : $widget::class,
            (new Dashboard)->getWidgets(),
        );

        $this->assertContains(GreplioStatisticsWidget::class, $widgets);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->snapshot($tenant, $locationA, rating: 4.5, reviewCount: 100, syncedAt: now()->subDay());
        $asset = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id]);
        $this->scanEvents($tenant, $locationA, $asset, 4, now()->subDays(2));

        $html = Livewire::test(Dashboard::class)
            ->assertOk()
            ->html();

        $this->assertSame(4, substr_count($html, 'data-greplio-metric='));
        $this->assertSame(1, substr_count($html, 'data-greplio-statistics-table'));
        $this->assertStringContainsString('Portfolio snapshot', $html);
        $this->assertStringContainsString('View statistics', $html);
        $this->assertStringContainsString('Overall Google rating', $html);

        // The compact snapshot block must not contain the per-location table.
        $snapshotStart = strpos($html, 'data-greplio-portfolio-snapshot');
        $modalStart = strpos($html, 'Statistics by location');
        $this->assertNotFalse($snapshotStart);
        $this->assertNotFalse($modalStart);
        $this->assertGreaterThan($snapshotStart, $modalStart);

        $snapshotBlock = substr($html, $snapshotStart, $modalStart - $snapshotStart);
        $this->assertStringNotContainsString('<table', $snapshotBlock);
    }

    public function test_statistics_only_include_the_current_tenant(): void
    {
        [$tenant, $user, $locationA] = $this->fixture();
        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->snapshot($tenant, $locationA, rating: 4.0, reviewCount: 10, syncedAt: now()->subDay());

        $otherAsset = ReviewRequestAsset::factory()->create(['tenant_id' => $otherTenant->id, 'location_id' => $otherLocation->id]);
        $this->scanEvents($otherTenant, $otherLocation, $otherAsset, 99, now()->subDay());
        $this->snapshot($otherTenant, $otherLocation, rating: 1.0, reviewCount: 500, syncedAt: now()->subDay());

        $statistics = app(PortfolioStatisticsService::class)->forTenant($tenant, [$locationA->id], '30d');
        $kpis = collect($statistics['kpis'])->keyBy('key');

        $this->assertSame('4.00', $kpis['rating']['value']);
        $this->assertSame('10', $kpis['total_reviews']['value']);
        $this->assertSame('—', $kpis['qr_scans']['value']);
        $this->assertFalse($statistics['qr_measured']);
        $this->assertCount(1, $statistics['locations']);
        $this->assertSame($locationA->id, $statistics['locations'][0]['location_id']);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location, 3: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $locationA = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars', 'city' => 'New York']);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Harbour Grill', 'city' => 'Jersey City']);

        return [$tenant, $user, $locationA, $locationB];
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, array<string, mixed>>
     */
    private function kpis(Tenant $tenant, array $locationIds, string $period): array
    {
        return collect(app(PortfolioStatisticsService::class)->forTenant($tenant, $locationIds, $period)['kpis'])
            ->keyBy('key')
            ->all();
    }

    private function snapshot(Tenant $tenant, Location $location, float $rating, int $reviewCount, DateTimeInterface $syncedAt): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'rating_distribution' => [1 => 0, 2 => 0, 3 => 10, 4 => 40, 5 => 50],
            'synced_at' => $syncedAt,
        ]);
    }

    private function scanEvents(Tenant $tenant, Location $location, ReviewRequestAsset $asset, int $count, DateTimeInterface $scannedAt): void
    {
        ReviewRequestAssetScanEvent::factory()->count($count)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_request_asset_id' => $asset->id,
            'scanned_at' => $scannedAt,
        ]);
    }
}
