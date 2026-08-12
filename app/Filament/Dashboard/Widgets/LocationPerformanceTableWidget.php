<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\LocationPerformanceTableService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class LocationPerformanceTableWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.location-performance-table-widget';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    public string $period = '7d';

    /**
     * @return array<string, mixed>
     */
    public function tableData(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return ['rows' => []];
        }

        $locationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        return app(LocationPerformanceTableService::class)
            ->build($tenant->id, $locationIds, $this->period);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function periodOptions(): array
    {
        return [
            ['value' => '1d', 'label' => __('1 day')],
            ['value' => '7d', 'label' => __('7 days')],
            ['value' => '3m', 'label' => __('3 months')],
            ['value' => '6m', 'label' => __('6 months')],
            ['value' => '12m', 'label' => __('12 months')],
        ];
    }

    public function changePeriod(string $period): void
    {
        $this->period = $period;
    }

    /**
     * Format rating change, e.g. +0.03 or — when data unavailable.
     */
    public function ratingChange(?float $current, ?float $previous): string
    {
        if ($current === null || $previous === null) {
            return '—';
        }

        $delta = round($current - $previous, 2);

        if ($delta === 0.0) {
            return '0.00';
        }

        return ($delta > 0 ? '+' : '').number_format($delta, 2);
    }

    /**
     * Format review growth for the period.
     */
    public function reviewGrowth(int $periodCount, ?int $previousTotal): string
    {
        if ($periodCount === 0) {
            return '—';
        }

        return '+'.$periodCount;
    }

    /**
     * Format a star count cell — show the count or 0.
     */
    public function starCount(array $counts, int $star): int
    {
        return $counts[$star] ?? 0;
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
