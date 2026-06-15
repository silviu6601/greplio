<?php

namespace Tests\Feature;

class GreplioDashboardUxTest extends FeatureTest
{
    public function test_dashboard_orders_header_cards_then_kpis_before_charts(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        $positions = [
            'header' => strpos($viewSource, 'data-dashboard-header-filters'),
            'kpis' => strpos($viewSource, 'data-dashboard-kpi-cards'),
            'growth_summary' => strpos($viewSource, 'data-dashboard-growth-summary'),
            'growth_chart' => strpos($viewSource, 'data-main-dashboard-chart="review-growth-line"'),
            'star_alerts' => strpos($viewSource, 'data-dashboard-star-breakdown'),
            'location_bar' => strpos($viewSource, 'data-main-dashboard-chart="reviews-by-location-bar"'),
            'locations' => strpos($viewSource, 'data-location-performance-table'),
            'funnel' => strpos($viewSource, 'data-review-growth-funnel'),
            'profile' => strpos($viewSource, 'data-google-profile-health'),
            'actions' => strpos($viewSource, 'data-recommended-actions'),
        ];

        foreach ($positions as $position) {
            $this->assertIsInt($position);
        }

        $this->assertLessThan($positions['kpis'], $positions['header']);
        $this->assertLessThan($positions['growth_summary'], $positions['kpis']);
        $this->assertLessThan($positions['growth_chart'], $positions['growth_summary']);
        $this->assertLessThan($positions['star_alerts'], $positions['growth_chart']);
        $this->assertLessThan($positions['location_bar'], $positions['star_alerts']);
        $this->assertLessThan($positions['locations'], $positions['location_bar']);
        $this->assertLessThan($positions['funnel'], $positions['locations']);
        $this->assertLessThan($positions['profile'], $positions['funnel']);
        $this->assertLessThan($positions['actions'], $positions['profile']);
    }

    public function test_dashboard_positions_itself_as_reputation_command_center_with_compact_filters(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        $this->assertStringContainsString('Reputation Command Center', $viewSource);
        $this->assertStringContainsString('Track reviews, risks, location health, QR growth, tasks, and recommended actions.', $viewSource);
        $this->assertStringContainsString('All locations', $viewSource);
        $this->assertStringContainsString('24h', $viewSource);
        $this->assertStringContainsString('7 days', $viewSource);
        $this->assertStringContainsString('31 days', $viewSource);
        $this->assertStringContainsString('90 days', $viewSource);
        $this->assertStringContainsString('Custom', $viewSource);
        $this->assertStringContainsString('Last synced:', $viewSource);
        $this->assertStringContainsString('Waiting for first sync', $viewSource);
    }

    public function test_dashboard_kpi_and_empty_state_copy_uses_honest_sources(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        foreach ([
            'Reputation Score',
            'Google rating',
            'Google total reviews',
            'New reviews',
            'Risk alerts',
            'Unanswered reviews',
            'QR / review link scans',
            'Staff tasks',
            'Started tracking this period',
            'No prior data',
            'Waiting for Business Profile sync',
            'QR scan tracking appears after QR assets are used.',
            'Star distribution appears when Business Profile sync includes distribution data.',
            'Review growth funnel',
            'More funnel stages appear after QR assets and review requests are used.',
            'Funnel appears after QR assets or review requests are used.',
            'Recommended actions',
        ] as $expected) {
            $this->assertStringContainsString($expected, $viewSource);
        }

        $this->assertStringNotContainsString('Trustpilot', $viewSource);
        $this->assertStringNotContainsString('Tripadvisor', $viewSource);
        $this->assertStringNotContainsString('DataForSEO', $viewSource);
    }

    public function test_dashboard_chart_view_uses_real_svg_charts_and_honest_sources(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        $this->assertStringContainsString('data-main-dashboard-chart="review-growth-line"', $viewSource);
        $this->assertStringContainsString('data-chart-type="line"', $viewSource);
        $this->assertStringContainsString('<polyline', $viewSource);
        $this->assertStringContainsString('data-main-dashboard-chart="reviews-by-location-bar"', $viewSource);
        $this->assertStringContainsString('Google total reviews by location from Business Profile snapshots.', $viewSource);
        $this->assertStringContainsString('data-chart-type="donut"', $viewSource);
        $this->assertStringContainsString('data-chart-type="funnel"', $viewSource);
        $this->assertStringContainsString('Source: Synced reviews', $viewSource);
        $this->assertStringContainsString('Source: Business Profile snapshot distribution', $viewSource);
        $this->assertStringContainsString('data-chart-scroll="none"', $viewSource);
        $this->assertStringNotContainsString('Trustpilot', $viewSource);
        $this->assertStringNotContainsString('Tripadvisor', $viewSource);
    }

    public function test_dashboard_has_no_duplicate_action_queue_blocks(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        $this->assertSame(1, substr_count($viewSource, 'data-recommended-actions'));
        $this->assertStringNotContainsString('Action queue', $viewSource);
    }

    public function test_dashboard_kpi_source_labels_are_profile_or_activity_specific(): void
    {
        $statsSource = file_get_contents(app_path('Filament/Dashboard/Widgets/ReviewOperationsOverviewWidget.php'));

        $this->assertStringContainsString('Official profile rating · Business Profile snapshot', $statsSource);
        $this->assertStringContainsString('Official profile review count · Business Profile snapshot', $statsSource);
        $this->assertStringContainsString('Synced during selected period · Synced reviews', $statsSource);
        $this->assertStringContainsString('Risk alerts still open · Synced review analysis', $statsSource);
        $this->assertStringContainsString('Requires human review · Drafts', $statsSource);
    }
}
