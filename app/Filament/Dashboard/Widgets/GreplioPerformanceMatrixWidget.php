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

    protected static ?int $sort = 15;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** Canonical dashboard scope: null = all accessible locations. */
    public ?int $matrixLocationId = null;

    /** Mobile shows one period column at a time. */
    public string $matrixPeriod = '30d';

    /** Category filter chips; 'all' keeps the complete table. */
    public string $matrixCategory = 'all';

    /**
     * Request-scoped memoization: the view, the category chips and the category
     * filter all read the same composed result, so the batched service runs once
     * per render instead of once per accessor.
     *
     * @var array<string, mixed>|null
     */
    private ?array $matrixResult = null;

    private ?string $matrixResultKey = null;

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

        $locationIds = $this->matrixLocationIds();
        $key = $tenant->id.':'.implode(',', $locationIds);

        if ($this->matrixResultKey !== $key || $this->matrixResult === null) {
            $this->matrixResult = app(PerformanceMatrixService::class)->forTenant($tenant, $locationIds);
            $this->matrixResultKey = $key;
        }

        return $this->matrixResult;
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

    public function selectCategory(string $category): void
    {
        $this->matrixCategory = $category === '' ? 'all' : $category;
    }

    /**
     * @return array<string, string>
     */
    public function categoryOptions(): array
    {
        $options = ['all' => __('All')];

        foreach ($this->matrix()['categories'] ?? [] as $category) {
            $options[$category['key']] = $category['label'];
        }

        return $options;
    }

    /**
     * Rows for the current category filter, from the same single matrix result.
     *
     * @return array<int, array<string, mixed>>
     */
    public function visibleCategories(): array
    {
        $categories = $this->matrix()['categories'] ?? [];

        if ($this->matrixCategory === 'all') {
            return $categories;
        }

        $filtered = array_values(array_filter(
            $categories,
            fn (array $category): bool => $category['key'] === $this->matrixCategory,
        ));

        return $filtered === [] ? $categories : $filtered;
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
