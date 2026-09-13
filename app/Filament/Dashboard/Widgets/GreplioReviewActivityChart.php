<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\On;

/**
 * Step 24A — review volume for the selected period, with a small low-star
 * series so attention-worthy activity is visible without chart noise.
 */
class GreplioReviewActivityChart extends ChartWidget
{
    use InteractsWithExecutiveDashboard;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 1;

    /**
     * Step 24A.1 — charts are secondary to the action; keep the panel compact.
     */
    protected ?string $maxHeight = '190px';

    public string $trendPeriod = GreplioDashboardTrendService::DEFAULT_PERIOD;

    #[On('greplio-trend-period-changed')]
    public function syncTrendPeriod(string $period): void
    {
        $this->trendPeriod = $this->normalizeTrendPeriod($period);
    }

    public function getHeading(): string
    {
        return __('Review activity');
    }

    public function getDescription(): ?string
    {
        $series = $this->series();

        if (! $series['has_data']) {
            return __('No reviews in this period');
        }

        return trans_choice(
            '{1} :count review observed in :period|[2,*] :count reviews observed in :period',
            $series['total_count'],
            ['count' => $series['total_count'], 'period' => strtolower($this->executiveDashboard()->periodLabel($this->trendPeriod))],
        );
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $series = $this->series();

        return [
            'datasets' => [
                [
                    'label' => __('Observed reviews'),
                    'data' => $series['total'],
                    'backgroundColor' => 'rgba(13, 148, 136, 0.7)',
                ],
                [
                    'label' => __('Observed low-star reviews (1–2★)'),
                    'data' => $series['low_star'],
                    'backgroundColor' => 'rgba(234, 88, 12, 0.7)',
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'maintainAspectRatio' => false,
            'plugins' => [
                'legend' => ['display' => true, 'position' => 'bottom'],
            ],
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => ['precision' => 0],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function series(): array
    {
        $tenant = $this->dashboardTenant();

        if ($tenant === null) {
            return ['labels' => [], 'total' => [], 'low_star' => [], 'has_data' => false, 'total_count' => 0, 'low_star_count' => 0];
        }

        return $this->executiveDashboard()->reviewActivity(
            $tenant,
            $this->dashboardLocationIds(),
            $this->trendPeriod,
        );
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant
            && auth()->user()?->canAccessTenant($tenant) === true
            && config('services.greplio.executive_dashboard_enabled', true) === true;
    }
}
