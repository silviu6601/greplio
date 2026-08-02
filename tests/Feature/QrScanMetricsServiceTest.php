<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestAssetStatus;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\Greplio\Reporting\QrScanMetricsService;
use App\Services\Greplio\ReputationReportService;
use Carbon\Carbon;

class QrScanMetricsServiceTest extends FeatureTest
{
    public function test_location_with_multiple_assets_sums_scan_count_correctly(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 3,
            'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);
        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 7,
            'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);

        $metrics = app(QrScanMetricsService::class)->locationMetrics($tenant, $location);

        $this->assertSame(10, $metrics['qr_total_scans']);
        $this->assertSame(2, $metrics['qr_active_assets_count']);
        $this->assertSame(2, $metrics['qr_total_assets_count']);
    }

    public function test_location_with_no_assets_returns_zero(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $metrics = app(QrScanMetricsService::class)->locationMetrics($tenant, $location);

        $this->assertSame(0, $metrics['qr_total_scans']);
        $this->assertSame(0, $metrics['qr_active_assets_count']);
        $this->assertSame(0, $metrics['qr_total_assets_count']);
        $this->assertNull($metrics['qr_last_scanned_at']);
    }

    public function test_inactive_assets_still_count_toward_historical_total(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 5,
            'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);
        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 12,
            'status' => ReviewRequestAssetStatus::INACTIVE,
        ]);

        $metrics = app(QrScanMetricsService::class)->locationMetrics($tenant, $location);

        $this->assertSame(17, $metrics['qr_total_scans'], 'Historical total should include inactive assets');
        $this->assertSame(1, $metrics['qr_active_assets_count'], 'Active count should only include active assets');
        $this->assertSame(2, $metrics['qr_total_assets_count']);
    }

    public function test_last_scan_uses_latest_last_scanned_at(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $older = now()->subDays(10);
        $newer = now()->subHours(2);

        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 1,
            'last_scanned_at' => $older,
            'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);
        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 1,
            'last_scanned_at' => $newer,
            'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);

        $metrics = app(QrScanMetricsService::class)->locationMetrics($tenant, $location);

        $this->assertNotNull($metrics['qr_last_scanned_at']);
        $lastScan = $metrics['qr_last_scanned_at'];
        $lastScanTimestamp = $lastScan instanceof Carbon ? $lastScan->timestamp : strtotime((string) $lastScan);
        $this->assertSame($newer->timestamp, $lastScanTimestamp);
    }

    public function test_tenant_isolation_scans_from_another_tenant_not_counted(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $locationA->id,
            'tenant_id' => $tenantA->id,
            'scan_count' => 5,
        ]);
        ReviewRequestAsset::factory()->create([
            'location_id' => $locationB->id,
            'tenant_id' => $tenantB->id,
            'scan_count' => 20,
        ]);

        $metricsA = app(QrScanMetricsService::class)->locationMetrics($tenantA, $locationA);

        $this->assertSame(5, $metricsA['qr_total_scans']);
    }

    public function test_portfolio_metrics_aggregate_across_locations(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc3 = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'scan_count' => 5, 'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);
        ReviewRequestAsset::factory()->create([
            'location_id' => $loc2->id, 'tenant_id' => $tenant->id, 'scan_count' => 10, 'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);

        $portfolio = app(QrScanMetricsService::class)->portfolioMetrics($tenant, [$loc1->id, $loc2->id, $loc3->id]);

        $this->assertSame(15, $portfolio['qr_total_scans']);
        $this->assertSame(2, $portfolio['qr_locations_with_scans_count']);
        $this->assertSame(1, $portfolio['qr_locations_without_scans_count']);
        $this->assertSame(2, $portfolio['qr_locations_with_active_asset']);
        $this->assertSame(1, $portfolio['qr_locations_with_no_active_asset']);
    }

    public function test_top_scanned_locations_ordered_correctly(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Alpha']);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Beta']);
        $loc3 = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Gamma']);

        ReviewRequestAsset::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'scan_count' => 50,
        ]);
        ReviewRequestAsset::factory()->create([
            'location_id' => $loc2->id, 'tenant_id' => $tenant->id, 'scan_count' => 100,
        ]);
        ReviewRequestAsset::factory()->create([
            'location_id' => $loc3->id, 'tenant_id' => $tenant->id, 'scan_count' => 75,
        ]);

        $top = app(QrScanMetricsService::class)->topScannedLocations($tenant, [$loc1->id, $loc2->id, $loc3->id], 3);

        $this->assertCount(3, $top);
        $this->assertSame('Beta', $top[0]['location_name']);
        $this->assertSame(100, $top[0]['qr_total_scans']);
        $this->assertSame('Gamma', $top[1]['location_name']);
        $this->assertSame('Alpha', $top[2]['location_name']);
    }

    public function test_top_scanned_locations_excludes_zero_scans(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'scan_count' => 5,
        ]);

        $top = app(QrScanMetricsService::class)->topScannedLocations($tenant, [$loc1->id, $loc2->id], 5);

        $this->assertCount(1, $top);
        $this->assertSame(5, $top[0]['qr_total_scans']);
    }

    public function test_batch_location_metrics_returns_all_location_ids(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'scan_count' => 8,
        ]);

        $batch = app(QrScanMetricsService::class)->batchLocationMetrics($tenant, [$loc1->id, $loc2->id]);

        $this->assertCount(2, $batch);
        $loc1Metrics = $batch->firstWhere('location_id', $loc1->id);
        $loc2Metrics = $batch->firstWhere('location_id', $loc2->id);
        $this->assertSame(8, $loc1Metrics['qr_total_scans']);
        $this->assertSame(0, $loc2Metrics['qr_total_scans']);
    }

    public function test_dashboard_metrics_include_qr_scan_data(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 10,
            'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);

        $metricsService = app(GreplioDashboardMetricsService::class);
        $metrics = $metricsService->metricsForTenant($tenant, [$location->id]);

        $this->assertArrayHasKey('qr_total_scans', $metrics['stats']);
        $this->assertSame(10, $metrics['stats']['qr_total_scans']);
        $this->assertArrayHasKey('qr_locations_with_scans', $metrics['stats']);
        $this->assertSame(1, $metrics['stats']['qr_locations_with_scans']);
        $this->assertArrayHasKey('qr_scan_metrics', $metrics);
        $this->assertSame(10, $metrics['qr_scan_metrics']['qr_total_scans']);
    }

    public function test_report_metrics_include_qr_scan_data(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestAsset::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'scan_count' => 7,
            'status' => ReviewRequestAssetStatus::ACTIVE,
        ]);

        $reportService = app(ReputationReportService::class);
        $metrics = $reportService->metricsForLocations(
            $tenant,
            now()->startOfMonth(),
            now()->endOfMonth(),
            [$location->id],
        );

        $this->assertArrayHasKey('qr_scan_metrics', $metrics);
        $this->assertSame(7, $metrics['qr_scan_metrics']['qr_total_scans']);
        $this->assertArrayHasKey('qr_location_metrics', $metrics);
        $locMetrics = $metrics['qr_location_metrics']->firstWhere('location_id', $location->id);
        $this->assertSame(7, $locMetrics['qr_total_scans']);
    }
}
