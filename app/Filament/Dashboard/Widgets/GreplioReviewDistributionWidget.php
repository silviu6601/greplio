<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

/**
 * Step 24A.2 — current review distribution (secondary reputation detail).
 *
 * Owner-level star distribution from the latest Google profile snapshot per
 * location (never an incomplete review sample). Rendered as a CSS donut plus
 * labelled count/percentage bars, below the executive cockpit. Not a primary
 * trend chart.
 */
class GreplioReviewDistributionWidget extends Widget
{
    use InteractsWithExecutiveDashboard;

    protected string $view = 'filament.dashboard.widgets.greplio-review-distribution';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public string $trendPeriod = GreplioDashboardTrendService::DEFAULT_PERIOD;

    #[On('greplio-trend-period-changed')]
    public function syncTrendPeriod(string $period): void
    {
        $this->trendPeriod = $this->normalizeTrendPeriod($period);
    }

    /**
     * @return array<string, mixed>
     */
    public function distribution(): array
    {
        $tenant = $this->dashboardTenant();

        if ($tenant === null) {
            return [];
        }

        return $this->executiveDashboard()->distribution($tenant, $this->dashboardLocationIds(), $this->trendPeriod);
    }

    /**
     * CSS conic-gradient stops for the donut (5★ → 1★).
     */
    public function donutGradient(): string
    {
        $distribution = $this->distribution();
        $rows = $distribution['rows'] ?? [];
        $total = (int) ($distribution['total'] ?? 0);

        if ($total === 0) {
            return 'conic-gradient(#e5e7eb 0 100%)';
        }

        $colors = [
            5 => '#059669',
            4 => '#34d399',
            3 => '#f59e0b',
            2 => '#f97316',
            1 => '#dc2626',
        ];
        $stops = [];
        $cursor = 0.0;

        foreach ($rows as $row) {
            $percent = (float) ($row['percent'] ?? 0);
            $next = min(100.0, $cursor + $percent);
            $stops[] = sprintf('%s %.2f%% %.2f%%', $colors[$row['star']] ?? '#9ca3af', $cursor, $next);
            $cursor = $next;
        }

        return 'conic-gradient('.implode(', ', $stops).')';
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant
            && auth()->user()?->canAccessTenant($tenant) === true
            && config('services.greplio.executive_dashboard_enabled', true) === true;
    }
}
