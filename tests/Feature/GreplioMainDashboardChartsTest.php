<?php

namespace Tests\Feature;

class GreplioMainDashboardChartsTest extends FeatureTest
{
    public function test_dashboard_uses_simple_source_labeled_charts_without_unsupported_sources(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        foreach ([
            'data-main-dashboard-chart="review-activity-line"',
            'data-chart-type="line"',
            'Source: Synced reviews',
            'data-main-dashboard-chart="official-rating-trend"',
            'Source: Business Profile snapshots',
            'data-main-dashboard-chart="reviews-by-location-bar"',
            'Source: Business Profile snapshot',
            'data-main-dashboard-chart="rating-distribution"',
            'Rating distribution appears when the profile sync includes distribution data.',
            'data-main-dashboard-chart="alert-severity-split"',
            'Source: Risk alerts',
        ] as $expected) {
            $this->assertStringContainsString($expected, $viewSource);
        }

        $this->assertStringNotContainsString('Trustpilot', $viewSource);
        $this->assertStringNotContainsString('Tripadvisor', $viewSource);
        $this->assertStringNotContainsString('provider debug', strtolower($viewSource));
        $this->assertStringNotContainsString('overflow-x-auto', $viewSource);
    }
}
