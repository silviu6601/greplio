<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use Filament\Facades\Filament;
use Livewire\Livewire;
use ReflectionClass;

class GreplioDashboardUxTest extends FeatureTest
{
    public function test_dashboard_is_reputation_command_center_with_filters_kpis_growth_and_charts(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        foreach ([
            'Reputation Command Center',
            'Track reviews, risks, location health, QR growth, tasks, and recommended actions.',
            'data-dashboard-header-filters',
            'All locations',
            '24 hours',
            '7 days',
            '31 days',
            'Date range affects activity, growth, alerts, tasks, QR scans, and review trends.',
            'data-dashboard-kpi-cards',
            'Reputation score',
            'Google rating',
            'Google total reviews',
            'New reviews',
            'Risk alerts',
            'Unanswered',
            'QR / link scans',
            'Open staff tasks',
            'data-dashboard-growth-summary',
            'Recommended actions from real Greplio records.',
            'data-main-dashboard-chart="review-activity-line"',
            'data-main-dashboard-chart="official-rating-trend"',
            'data-main-dashboard-chart="reviews-by-location-bar"',
            'data-main-dashboard-chart="rating-distribution"',
            'data-main-dashboard-chart="alert-severity-split"',
        ] as $expected) {
            $this->assertStringContainsString($expected, $viewSource);
        }
    }

    public function test_dashboard_preserves_health_scorecards_and_honest_empty_states(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/dashboard.blade.php'));

        foreach ([
            'data-location-scorecards-overview',
            'Location health',
            'Score :score',
            'health_label',
            'Health score',
            'Waiting for profile snapshot history.',
            'Need more synced review days to show a trend.',
            'Tracking begins after QR assets are used',
            'Source: Business Profile snapshot',
            'Source: Synced reviews',
        ] as $expected) {
            $this->assertStringContainsString($expected, $viewSource);
        }

        $this->assertStringNotContainsString('Trustpilot', $viewSource);
        $this->assertStringNotContainsString('Tripadvisor', $viewSource);
        $this->assertStringNotContainsString('DataForSEO', $viewSource);
    }

    public function test_dashboard_page_uses_metrics_service_and_location_scoping(): void
    {
        $pageSource = file_get_contents((new ReflectionClass(Dashboard::class))->getFileName());

        $this->assertStringContainsString('GreplioDashboardMetricsService::class', $pageSource);
        $this->assertStringContainsString('LocationScopedDashboardResource::locationIds()', $pageSource);
        $this->assertStringContainsString('LocationScorecardService::class', $pageSource);
    }

    public function test_dashboard_renders_for_review_viewer(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(Dashboard::class)
            ->assertSee('Reputation Command Center')
            ->assertSee('Waiting for Business Profile sync')
            ->assertSee('Need more synced review days to show a trend.');
    }
}
