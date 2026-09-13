<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\On;

/**
 * Step 24A — Google rating trend from persisted owner metrics only. Buckets
 * without a real snapshot observation stay empty; insufficient history shows
 * an honest empty state instead of a fabricated curve.
 */
class GreplioReputationTrendChart extends ChartWidget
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
        return __('Google rating trend');
    }

    public function getDescription(): ?string
    {
        if (! $this->series()['has_history']) {
            return __('Not enough rating history yet');
        }

        $range = $this->ratingAxisRange();

        return __(':period · rating axis :min–:max', [
            'period' => $this->executiveDashboard()->periodLabel($this->trendPeriod),
            'min' => number_format($range['min'], 1),
            'max' => number_format($range['max'], 1),
        ]);
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $series = $this->series();

        if (! $series['has_history']) {
            return ['datasets' => [], 'labels' => []];
        }

        return [
            'datasets' => [
                [
                    'label' => __('Google rating'),
                    'data' => $series['data'],
                    'borderColor' => 'rgb(13, 148, 136)',
                    'backgroundColor' => 'rgba(13, 148, 136, 0.1)',
                    'tension' => 0.3,
                    'spanGaps' => false,
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    /**
     * Truthful, non-exaggerating reputation axis. A rating portfolio is never
     * plotted on a zoomed ~4.2–4.4 window: the axis always uses a stable
     * reputation range so a 0.05 movement looks like a 0.05 movement.
     *
     * @return array{min: float, max: float, step: float}
     */
    public function ratingAxisRange(): array
    {
        $points = array_values(array_filter(
            $this->series()['data'],
            static fn (mixed $value): bool => is_numeric($value),
        ));

        $min = $points === [] ? 3.0 : (float) min($points);

        return [
            'min' => $min >= 3.5 ? 3.0 : 1.0,
            'max' => 5.0,
            'step' => 0.5,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        $range = $this->ratingAxisRange();

        return [
            'maintainAspectRatio' => false,
            'plugins' => [
                'legend' => ['display' => false],
            ],
            'scales' => [
                'y' => [
                    'min' => $range['min'],
                    'max' => $range['max'],
                    'ticks' => ['stepSize' => $range['step']],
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
            return ['labels' => [], 'data' => [], 'has_history' => false, 'observations' => 0];
        }

        return $this->executiveDashboard()->reputationTrend(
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
