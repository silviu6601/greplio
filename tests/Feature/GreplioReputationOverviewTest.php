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
        $this->assertStringContainsString('What needs attention', $viewSource);
        $this->assertStringContainsString('Recent synced reviews', $viewSource);
        $this->assertStringContainsString('Sources / Profile', $viewSource);
        $this->assertStringContainsString('Business Profile snapshot = official profile-level rating/count from sync.', $viewSource);
        $this->assertStringContainsString('Synced reviews = recent imported review rows.', $viewSource);
        $this->assertStringContainsString('Draft = requires human review. AI replies are drafts requiring human review.', $viewSource);
        $this->assertStringContainsString('Advisory = review before publishing. Greplio does not post to Google automatically.', $viewSource);
        $this->assertStringContainsString('Business Profile snapshot', $viewSource);
        $this->assertStringContainsString('Waiting for Business Profile sync', $viewSource);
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
        $this->assertStringContainsString('Trends appear after Greplio has multiple days of data.', $viewSource);
        $this->assertStringContainsString('Rating distribution appears when the profile sync includes distribution data.', $viewSource);
        $this->assertStringNotContainsString('Average Rating 0.00', $viewSource);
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
