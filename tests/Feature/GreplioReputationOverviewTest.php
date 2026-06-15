<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\Overview;
use ReflectionClass;

class GreplioReputationOverviewTest extends FeatureTest
{
    public function test_overview_uses_clear_data_source_labels_and_action_first_sections(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString('Google rating', $viewSource);
        $this->assertStringContainsString('Google total reviews', $viewSource);
        $this->assertStringContainsString('From latest Business Profile sync', $viewSource);
        $this->assertStringContainsString('Synced during selected period', $viewSource);
        $this->assertStringContainsString('Analyze rating trends, review activity, sources, risks, and location performance.', $viewSource);
        $this->assertStringContainsString('Overview is the deeper analytics page for performance, synced reviews, Google profile source data, and advisory SEO opportunities.', $viewSource);
        $this->assertStringContainsString('data-overview-intro', $viewSource);
        $this->assertStringContainsString('Recent synced reviews', $viewSource);
        $this->assertStringContainsString('Sources / Profile', $viewSource);
        $this->assertStringContainsString('Business Profile snapshot = official profile-level rating/count from sync.', $viewSource);
        $this->assertStringContainsString('Synced reviews = recent imported review rows.', $viewSource);
        $this->assertStringContainsString('Draft = requires human review. AI replies are drafts requiring human review.', $viewSource);
        $this->assertStringContainsString('Advisory = review before publishing. Greplio does not post to Google automatically.', $viewSource);
    }

    public function test_overview_chart_types_match_the_question_and_skip_insufficient_data(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString('data-overview-chart="review-trend-line"', $viewSource);
        $this->assertStringContainsString('data-chart-type="line"', $viewSource);
        $this->assertStringContainsString('data-overview-chart="location-performance-bar"', $viewSource);
        $this->assertStringContainsString('data-chart-type="bar"', $viewSource);
        $this->assertStringContainsString('data-overview-chart="rating-distribution-donut"', $viewSource);
        $this->assertStringContainsString('data-chart-type="donut"', $viewSource);
        $this->assertStringContainsString('Trends appear after Greplio has multiple days of synced reviews.', $viewSource);
        $this->assertStringContainsString('Rating distribution appears when the profile sync includes distribution data.', $viewSource);
        $this->assertStringContainsString('Source: From synced review activity', $viewSource);
        $this->assertStringContainsString('Source: From latest Business Profile sync', $viewSource);
        $this->assertStringContainsString('Source: Business Profile snapshot distribution', $viewSource);
        $this->assertStringContainsString('data-chart-scroll="none"', $viewSource);
        $this->assertStringNotContainsString('min-w-[720px]', $viewSource);
        $this->assertStringNotContainsString('Average Rating 0.00', $viewSource);
    }

    public function test_overview_is_analytics_focused_not_dashboard_setup_copy(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));
        $filterPosition = strpos($viewSource, 'wire:model.live="period"');
        $kpiPosition = strpos($viewSource, 'data-overview-kpi-cards');
        $chartPosition = strpos($viewSource, 'data-overview-chart="review-trend-line"');

        $this->assertIsInt($filterPosition);
        $this->assertIsInt($kpiPosition);
        $this->assertIsInt($chartPosition);
        $this->assertLessThan($kpiPosition, $filterPosition);
        $this->assertLessThan($chartPosition, $kpiPosition);
        $this->assertStringNotContainsString('data-greplio-dashboard-start-here', $viewSource);
        $this->assertStringNotContainsString('data-location-scorecards-overview', $viewSource);
    }

    public function test_overview_page_delegates_metrics_to_dashboard_metrics_service(): void
    {
        $pageSource = file_get_contents((new ReflectionClass(Overview::class))->getFileName());

        $this->assertStringContainsString('GreplioDashboardMetricsService::class', $pageSource);
        $this->assertStringContainsString('metricsForTenant($tenant, $accessibleLocationIds, $this->location_id, $start, $end)', $pageSource);
        $this->assertStringContainsString('LocationScopedDashboardResource::locationIds()', $pageSource);
    }

    public function test_review_table_and_profile_table_keep_hq_owner_language_simple(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString('Reviews appear after the first review sync completes.', $viewSource);
        $this->assertStringContainsString('Waiting for first Business Profile sync.', $viewSource);
        $this->assertStringContainsString('Reviews appear after review sync completes.', $viewSource);
        $this->assertStringContainsString('Review excerpt', $viewSource);
        $this->assertStringContainsString('Profile health/status', $viewSource);
        $this->assertStringContainsString('Google only. Profile rating and total reviews come from the latest Business Profile snapshot.', $viewSource);
        $this->assertStringNotContainsString('DataForSEO', $viewSource);
        $this->assertStringNotContainsString('api_key', strtolower($viewSource));
    }
}
