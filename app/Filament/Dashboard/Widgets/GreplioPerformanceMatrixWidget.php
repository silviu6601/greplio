<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\Reporting\PerformanceMatrixService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 36B.4 — Performance over time.
 *
 * The deeper prove-value layer on Home: periods are columns, metrics are rows,
 * for the canonical Dashboard scope (all accessible locations, or one selected
 * location). Reads one batched result from PerformanceMatrixService — no second
 * calculation path, no provider or AI calls on render.
 */
class GreplioPerformanceMatrixWidget extends Widget
{
    use InteractsWithExecutiveDashboard;

    private const PERIOD_KEYS = ['24h', '30d', '90d', '180d', '365d'];

    protected string $view = 'filament.dashboard.widgets.greplio-performance-matrix';

    protected static ?int $sort = 25;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** Canonical dashboard scope: null = all accessible locations. */
    public ?int $matrixLocationId = null;

    /** Mobile shows one period column at a time. */
    public string $matrixPeriod = '30d';

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function matrix(): array
    {
        $tenant = $this->dashboardTenant();

        if (! $tenant instanceof Tenant) {
            return [
                'has_locations' => false,
                'location_count' => 0,
                'periods' => [],
                'categories' => [],
                'definitions' => [],
            ];
        }

        return app(PerformanceMatrixService::class)->forTenant($tenant, $this->matrixLocationIds());
    }

    /**
     * @return array<int, int>
     */
    protected function matrixLocationIds(): array
    {
        $accessible = $this->dashboardLocationIds();

        if ($this->matrixLocationId !== null && in_array($this->matrixLocationId, $accessible, true)) {
            return [$this->matrixLocationId];
        }

        return $accessible;
    }

    /**
     * @return array<int, string>
     */
    public function locationOptions(): array
    {
        $tenant = $this->dashboardTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        return $tenant->locations()
            ->whereIn('id', $this->dashboardLocationIds())
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function updatedMatrixPeriod(string $value): void
    {
        if (! in_array($value, self::PERIOD_KEYS, true)) {
            $this->matrixPeriod = '30d';
        }
    }

    public function updatedMatrixLocationId(mixed $value): void
    {
        $value = $value === '' || $value === null ? null : (int) $value;
        $this->matrixLocationId = $value;
    }

    /** Mobile period chip: show one period column at a time. */
    public function selectPeriod(string $period): void
    {
        $this->matrixPeriod = in_array($period, self::PERIOD_KEYS, true) ? $period : '30d';
    }

    /**
     * Tone for an evaluative metric change. Neutral semantics never get colour.
     */
    public function tone(string $semantic): string
    {
        return match ($semantic) {
            'positive' => 'positive',
            'warning' => 'warning',
            default => 'neutral',
        };
    }
}
