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
        return $this->series()['has_history']
            ? $this->executiveDashboard()->periodLabel($this->trendPeriod)
            : __('Not enough rating history yet');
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
