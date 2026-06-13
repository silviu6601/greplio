<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\Overview;
use ReflectionClass;

class OverviewPageTest extends FeatureTest
{
    public function test_overview_page_exposes_reputation_dashboard_sections(): void
    {
        $pageSource = file_get_contents((new ReflectionClass(Overview::class))->getFileName());
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString("protected string \$view = 'filament.dashboard.pages.overview'", $pageSource);
        $this->assertStringContainsString('GreplioDashboardMetricsService::class', $pageSource);
        $this->assertStringContainsString('canonical_average_rating', $viewSource);
        $this->assertStringContainsString('canonical_total_reviews', $viewSource);
        $this->assertStringContainsString('new_reviews_in_period', $viewSource);
        $this->assertStringContainsString('unanswered_reviews', $viewSource);
        $this->assertStringContainsString('open_risk_alerts', $viewSource);
        $this->assertStringContainsString('pending_reply_drafts', $viewSource);
        $this->assertStringContainsString('open_staff_tasks', $viewSource);
        $this->assertStringContainsString('profile_sync_status', $viewSource);
        $this->assertStringContainsString('data-overview-intro', $viewSource);
        $this->assertStringContainsString('data-overview-kpi-cards', $viewSource);
        $this->assertStringContainsString('data-overview-chart="review-trend-line"', $viewSource);
        $this->assertStringContainsString('data-overview-chart="location-performance-bar"', $viewSource);
        $this->assertStringContainsString('data-recent-reviews-table', $viewSource);
        $this->assertStringContainsString('data-location-profile-status-table', $viewSource);
        $this->assertStringContainsString('data-data-source-legend', $viewSource);
    }

    public function test_overview_page_defaults_to_monthly_period(): void
    {
        $pageSource = file_get_contents((new ReflectionClass(Overview::class))->getFileName());

        $this->assertStringContainsString("public string \$period = 'monthly';", $pageSource);
        $this->assertStringContainsString('now()->startOfMonth()->toDateString()', $pageSource);
        $this->assertStringContainsString('now()->endOfMonth()->toDateString()', $pageSource);
    }
}
