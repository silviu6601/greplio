<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\Greplio\Reporting\ReviewRequestMetricsService;
use App\Services\Greplio\ReputationReportService;
use Carbon\Carbon;

class ReviewRequestMetricsServiceTest extends FeatureTest
{
    public function test_location_with_campaigns_sums_sent_count_correctly(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'sent_count' => 10,
            'failed_count' => 2,
            'last_sent_at' => now()->subDays(3),
        ]);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'sent_count' => 25,
            'failed_count' => 0,
            'last_sent_at' => now()->subHour(),
        ]);

        $metrics = app(ReviewRequestMetricsService::class)->locationMetrics($tenant, $location);

        $this->assertSame(35, $metrics['review_requests_total_sent']);
        $this->assertSame(2, $metrics['review_requests_total_failed']);
        $this->assertSame(2, $metrics['review_requests_total_campaigns']);
    }

    public function test_location_with_no_campaigns_returns_zero(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $metrics = app(ReviewRequestMetricsService::class)->locationMetrics($tenant, $location);

        $this->assertSame(0, $metrics['review_requests_total_sent']);
        $this->assertSame(0, $metrics['review_requests_total_campaigns']);
        $this->assertSame(0, $metrics['review_requests_total_failed']);
        $this->assertNull($metrics['review_requests_last_sent_at']);
    }

    public function test_last_sent_uses_latest_last_sent_at(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $older = now()->subDays(10);
        $newer = now()->subHour();

        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'sent_count' => 5,
            'last_sent_at' => $older,
        ]);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'sent_count' => 8,
            'last_sent_at' => $newer,
        ]);

        $metrics = app(ReviewRequestMetricsService::class)->locationMetrics($tenant, $location);

        $this->assertNotNull($metrics['review_requests_last_sent_at']);
        $lastSent = $metrics['review_requests_last_sent_at'];
        $lastSentTs = $lastSent instanceof Carbon ? $lastSent->timestamp : strtotime((string) $lastSent);
        $this->assertSame($newer->timestamp, $lastSentTs);
    }

    public function test_tenant_isolation_other_tenant_not_counted(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $locationA->id,
            'tenant_id' => $tenantA->id,
            'sent_count' => 10,
        ]);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $locationB->id,
            'tenant_id' => $tenantB->id,
            'sent_count' => 50,
        ]);

        $metricsA = app(ReviewRequestMetricsService::class)->locationMetrics($tenantA, $locationA);

        $this->assertSame(10, $metricsA['review_requests_total_sent']);
    }

    public function test_portfolio_metrics_aggregate_across_locations(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc3 = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'sent_count' => 20,
        ]);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $loc2->id, 'tenant_id' => $tenant->id, 'sent_count' => 30,
        ]);

        $portfolio = app(ReviewRequestMetricsService::class)->portfolioMetrics($tenant, [$loc1->id, $loc2->id, $loc3->id]);

        $this->assertSame(50, $portfolio['review_requests_total_sent']);
        $this->assertSame(2, $portfolio['review_requests_locations_with']);
        $this->assertSame(1, $portfolio['review_requests_locations_without']);
        $this->assertSame(2, $portfolio['review_requests_total_campaigns']);
    }

    public function test_top_request_locations_ordered_correctly(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'First']);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second']);
        $loc3 = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Third']);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'sent_count' => 100,
        ]);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $loc2->id, 'tenant_id' => $tenant->id, 'sent_count' => 50,
        ]);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $loc3->id, 'tenant_id' => $tenant->id, 'sent_count' => 75,
        ]);

        $top = app(ReviewRequestMetricsService::class)->topRequestLocations($tenant, [$loc1->id, $loc2->id, $loc3->id], 3);

        $this->assertCount(3, $top);
        $this->assertSame('First', $top[0]['location_name']);
        $this->assertSame(100, $top[0]['total_sent']);
        $this->assertSame('Third', $top[1]['location_name']);
        $this->assertSame('Second', $top[2]['location_name']);
    }

    public function test_top_request_locations_excludes_zero_sent(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'sent_count' => 5,
        ]);

        $top = app(ReviewRequestMetricsService::class)->topRequestLocations($tenant, [$loc1->id, $loc2->id], 5);

        $this->assertCount(1, $top);
        $this->assertSame(5, $top[0]['total_sent']);
    }

    public function test_batch_location_metrics_returns_all_location_ids(): void
    {
        $tenant = $this->createTenant();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant->id]);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $loc1->id, 'tenant_id' => $tenant->id, 'sent_count' => 15,
        ]);

        $batch = app(ReviewRequestMetricsService::class)->batchLocationMetrics($tenant, [$loc1->id, $loc2->id]);

        $this->assertCount(2, $batch);
        $loc1Metrics = $batch->firstWhere('location_id', $loc1->id);
        $loc2Metrics = $batch->firstWhere('location_id', $loc2->id);
        $this->assertSame(15, $loc1Metrics['review_requests_total_sent']);
        $this->assertSame(0, $loc2Metrics['review_requests_total_sent']);
    }

    public function test_dashboard_metrics_include_review_request_data(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'sent_count' => 20,
        ]);

        $metricsService = app(GreplioDashboardMetricsService::class);
        $metrics = $metricsService->metricsForTenant($tenant, [$location->id]);

        $this->assertArrayHasKey('review_requests_total_sent', $metrics['stats']);
        $this->assertSame(20, $metrics['stats']['review_requests_total_sent']);
        $this->assertArrayHasKey('review_requests_locations_with', $metrics['stats']);
        $this->assertSame(1, $metrics['stats']['review_requests_locations_with']);
        $this->assertArrayHasKey('review_request_metrics', $metrics);
        $this->assertSame(20, $metrics['review_request_metrics']['review_requests_total_sent']);
    }

    public function test_report_metrics_include_review_request_data(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $tenant->id,
            'sent_count' => 12,
        ]);

        $reportService = app(ReputationReportService::class);
        $metrics = $reportService->metricsForLocations(
            $tenant,
            now()->startOfMonth(),
            now()->endOfMonth(),
            [$location->id],
        );

        $this->assertArrayHasKey('review_request_metrics', $metrics);
        $this->assertSame(12, $metrics['review_request_metrics']['review_requests_total_sent']);
        $this->assertArrayHasKey('review_request_location_metrics', $metrics);
        $locMetrics = $metrics['review_request_location_metrics']->firstWhere('location_id', $location->id);
        $this->assertSame(12, $locMetrics['review_requests_total_sent']);
    }
}
