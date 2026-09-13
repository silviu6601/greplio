<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 24A — maximum four headline KPIs plus the single global trend period
 * selector (7 / 30 / 90 days, default 30). Changing the period only affects
 * trend/period facts; current-state surfaces are unaffected.
 */
class GreplioDashboardKpisWidget extends Widget
{
    use InteractsWithExecutiveDashboard;

    protected string $view = 'filament.dashboard.widgets.greplio-dashboard-kpis';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public string $trendPeriod = GreplioDashboardTrendService::DEFAULT_PERIOD;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function kpis(): array
    {
        $tenant = $this->dashboardTenant();
        $user = $this->dashboardUser();

        if ($tenant === null || $user === null) {
            return [];
        }

        return $this->executiveDashboard()->kpis(
            $tenant,
            $user,
            $this->dashboardLocationIds(),
            $this->trendPeriod,
        );
    }

    public function periodOptions(): array
    {
        return [
            '7d' => __('7 days'),
            '30d' => __('30 days'),
            '90d' => __('90 days'),
        ];
    }

    public function updatedTrendPeriod(string $value): void
    {
        $this->trendPeriod = $this->normalizeTrendPeriod($value);
        $this->dispatch('greplio-trend-period-changed', period: $this->trendPeriod);
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant
            && auth()->user()?->canAccessTenant($tenant) === true
            && config('services.greplio.executive_dashboard_enabled', true) === true;
    }
}
