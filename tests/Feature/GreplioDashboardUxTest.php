<?php

namespace Tests\Feature;

use App\Providers\Filament\DashboardPanelProvider;
use ReflectionClass;

class GreplioDashboardUxTest extends FeatureTest
{
    public function test_dashboard_orders_header_cards_then_kpis_before_charts(): void
    {
        $providerSource = file_get_contents((new ReflectionClass(DashboardPanelProvider::class))->getFileName());
        $widgetSource = strstr($providerSource, '->widgets([');

        $positions = [
            'welcome' => strpos($widgetSource, 'AccountWidget::class'),
            'getting_started' => strpos($widgetSource, 'GreplioGettingStartedWidget::class'),
            'attention_summary' => strpos($widgetSource, 'GreplioAttentionSummaryWidget::class'),
            'kpis' => strpos($widgetSource, 'ReviewOperationsOverviewWidget::class'),
            'charts' => strpos($widgetSource, 'GreplioAttentionWidget::class'),
        ];

        foreach ($positions as $position) {
            $this->assertIsInt($position);
        }

        $this->assertLessThan($positions['kpis'], $positions['welcome']);
        $this->assertLessThan($positions['kpis'], $positions['getting_started']);
        $this->assertLessThan($positions['kpis'], $positions['attention_summary']);
        $this->assertLessThan($positions['charts'], $positions['kpis']);
    }

    public function test_dashboard_chart_view_uses_real_svg_charts_and_honest_sources(): void
    {
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/widgets/greplio-attention-widget.blade.php'));

        $this->assertStringContainsString('data-main-dashboard-chart-count="2"', $viewSource);
        $this->assertStringContainsString('data-chart-type="line"', $viewSource);
        $this->assertStringContainsString('<polyline', $viewSource);
        $this->assertStringContainsString('data-chart-type="bar"', $viewSource);
        $this->assertStringContainsString('<rect', $viewSource);
        $this->assertStringContainsString('Source: From synced review activity', $viewSource);
        $this->assertStringContainsString('Source: From latest Business Profile sync', $viewSource);
        $this->assertStringContainsString('Location comparisons appear after Business Profile sync completes.', $viewSource);
        $this->assertStringContainsString('data-chart-scroll="none"', $viewSource);
        $this->assertStringNotContainsString('overflow-x-auto', $viewSource);
        $this->assertStringNotContainsString('min-w-[520px]', $viewSource);
        $this->assertStringNotContainsString('Trustpilot', $viewSource);
        $this->assertStringNotContainsString('Tripadvisor', $viewSource);
    }

    public function test_dashboard_uses_compact_attention_summary_and_separate_action_queue(): void
    {
        $summarySource = file_get_contents(resource_path('views/filament/dashboard/widgets/greplio-attention-summary-widget.blade.php'));
        $detailSource = file_get_contents(resource_path('views/filament/dashboard/widgets/greplio-attention-widget.blade.php'));

        $this->assertStringContainsString('What needs attention today', $summarySource);
        $this->assertStringContainsString('Risky reviews', $summarySource);
        $this->assertStringContainsString('Unanswered reviews', $summarySource);
        $this->assertStringContainsString('Pending reply drafts', $summarySource);
        $this->assertStringContainsString('View all alerts', $summarySource);
        $this->assertStringContainsString('Action queue', $detailSource);
        $this->assertStringContainsString('Recent activity', $detailSource);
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
