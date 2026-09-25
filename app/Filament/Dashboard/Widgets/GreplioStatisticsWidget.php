<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use App\Services\Greplio\Reporting\PortfolioStatisticsService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Dashboard statistics: the overall Google rating, the official review total,
 * QR scan volume and new review activity for the selected period — compared
 * with the previous equal-length period, for the whole portfolio and per
 * location. Pure reads composed by PortfolioStatisticsService.
 */
class GreplioStatisticsWidget extends Widget
{
    use InteractsWithExecutiveDashboard;

    protected string $view = 'filament.dashboard.widgets.greplio-statistics';

    protected static ?int $sort = 5;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public string $statisticsPeriod = GreplioDashboardTrendService::DEFAULT_PERIOD;

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function statistics(): array
    {
        $tenant = $this->dashboardTenant();
        $user = $this->dashboardUser();

        if (! $tenant instanceof Tenant || $user === null) {
            return ['kpis' => [], 'locations' => [], 'has_locations' => false, 'has_data' => false];
        }

        return app(PortfolioStatisticsService::class)->forTenant(
            $tenant,
            $this->dashboardLocationIds(),
            $this->normalizeTrendPeriod($this->statisticsPeriod),
        );
    }

    /**
     * @return array<string, string>
     */
    public function periodOptions(): array
    {
        return [
            '7d' => __('7 days'),
            '30d' => __('30 days'),
            '90d' => __('90 days'),
        ];
    }

    public function updatedStatisticsPeriod(string $value): void
    {
        $this->statisticsPeriod = $this->normalizeTrendPeriod($value);
    }

    /**
     * Semantic tone for a period change value, so table cells and KPI cards
     * read the same way. Null (no comparison) stays neutral.
     */
    public function changeTone(float|int|null $value, float $materialAt): string
    {
        if ($value === null || abs((float) $value) < $materialAt) {
            return 'neutral';
        }

        return $value > 0 ? 'positive' : 'warning';
    }
}
