<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Livewire\Attributes\On;

/**
 * Step 24A.2 — All Locations intelligence: one scannable table (attention
 * first) plus collapsed-by-default per-location detail.
 *
 * Uses array records from the Step 24A executive composition (no model table,
 * no N+1). Not the old home matrix: no 1d/7d/3m/6m/12m columns.
 */
class GreplioAllLocationsWidget extends TableWidget
{
    use InteractsWithExecutiveDashboard;

    protected string $view = 'filament.dashboard.widgets.greplio-all-locations';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public string $trendPeriod = GreplioDashboardTrendService::DEFAULT_PERIOD;

    #[On('greplio-trend-period-changed')]
    public function syncTrendPeriod(string $period): void
    {
        $this->trendPeriod = $this->normalizeTrendPeriod($period);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $sortColumn, ?string $sortDirection): array => $this->records($sortColumn, $sortDirection))
            ->columns([
                TextColumn::make('name')
                    ->label(__('Location'))
                    ->sortable()
                    ->weight('medium'),
                TextColumn::make('rating_label')
                    ->label(__('Rating'))
                    ->sortable(),
                TextColumn::make('rating_change_label')
                    ->label(__('Rating change'))
                    ->tooltip(__('Change in your Google rating during the selected period.'))
                    ->visibleFrom('md')
                    ->color(fn (array $record): string => $this->semanticColor($record['rating_change_semantic'] ?? 'neutral')),
                TextColumn::make('total_reviews_label')
                    ->label(__('Total reviews'))
                    ->tooltip(__('Total Google reviews from the latest profile data.'))
                    ->visibleFrom('md')
                    ->alignEnd(),
                TextColumn::make('new_reviews_label')
                    ->label(__('Reviews observed'))
                    ->tooltip(__('Reviews observed in synced Google data during the selected period (recent activity; may be partial).'))
                    ->visibleFrom('md')
                    ->alignEnd(),
                TextColumn::make('growth_label')
                    ->label(__('Total review growth'))
                    ->tooltip(__('Growth in the total number of Google reviews during the selected period (owner totals).'))
                    ->visibleFrom('lg')
                    ->color(fn (array $record): string => $this->semanticColor($record['review_growth_semantic'] ?? 'neutral')),
                TextColumn::make('low_star_label')
                    ->label(__('Low-star reviews'))
                    ->tooltip(__('1★ and 2★ reviews observed in the selected period.'))
                    ->visibleFrom('lg')
                    ->alignEnd(),
                TextColumn::make('status_label')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (array $record): string => $this->badgeColor($record['status_tone'] ?? 'neutral')),
                TextColumn::make('open')
                    ->label('')
                    ->state(__('Open'))
                    ->url(fn (array $record): string => (string) $record['url'])
                    ->color('primary')
                    ->alignEnd(),
            ])
            ->stackedOnMobile()
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->emptyStateHeading(__('No locations yet'))
            ->emptyStateDescription(__('Add a location to see reputation intelligence.'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function records(?string $sortColumn = null, ?string $sortDirection = null): array
    {
        $tenant = $this->dashboardTenant();
        $user = $this->dashboardUser();

        if ($tenant === null || $user === null) {
            return [];
        }

        $rows = $this->executiveDashboard()->locations(
            $tenant,
            $user,
            $this->dashboardLocationIds(),
            $this->trendPeriod,
        );

        if ($sortColumn !== null && $sortColumn !== '') {
            $rows = collect($rows)
                ->sortBy($sortColumn, SORT_REGULAR, $sortDirection === 'desc')
                ->values()
                ->all();
        }

        return array_map(fn (array $row): array => $this->withLabels($row), $rows);
    }

    /**
     * Collapsed-by-default per-location detail rows.
     *
     * @return array<int, array<string, mixed>>
     */
    public function locationDetails(): array
    {
        return $this->records();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withLabels(array $row): array
    {
        $row['rating_label'] = $row['rating'] === null ? '—' : number_format((float) $row['rating'], 2, '.', '');
        $row['rating_change_label'] = $this->movementLabel($row['rating_change'], $row['rating_change_direction'], decimals: 2);
        $row['total_reviews_label'] = $row['total_reviews'] === null ? '—' : number_format((int) $row['total_reviews']);
        $row['new_reviews_label'] = $row['new_reviews'] > 0 ? '+'.number_format((int) $row['new_reviews']) : '0';
        $row['growth_label'] = $row['review_growth_percent'] === null
            ? '—'
            : $this->movementLabel($row['review_growth_percent'], $row['review_growth_direction'], decimals: 1, suffix: '%');
        $row['low_star_label'] = number_format((int) $row['low_star_reviews']);

        return $row;
    }

    private function movementLabel(float|int|null $value, ?string $direction, int $decimals, string $suffix = ''): string
    {
        if ($value === null) {
            return '—';
        }

        $magnitude = number_format(abs((float) $value), $decimals, '.', '');

        return match ($direction) {
            'up' => '▲ +'.$magnitude.$suffix,
            'down' => '▼ -'.$magnitude.$suffix,
            default => ($decimals === 2 ? '0.00' : '0.0').$suffix,
        };
    }

    private function semanticColor(string $semantic): string
    {
        return match ($semantic) {
            'positive' => 'success',
            'warning' => 'warning',
            'danger' => 'danger',
            default => 'gray',
        };
    }

    private function badgeColor(string $tone): string
    {
        return match ($tone) {
            'positive' => 'success',
            'warning' => 'warning',
            'danger' => 'danger',
            default => 'gray',
        };
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant || auth()->user()?->canAccessTenant($tenant) !== true) {
            return false;
        }

        if (config('services.greplio.executive_dashboard_enabled', true) !== true) {
            return false;
        }

        // Single-location workspaces get the distribution + detail card only.
        return LocationScopedDashboardResource::locationIds()->count() > 1;
    }
}
