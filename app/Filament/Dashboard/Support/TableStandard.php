<?php

namespace App\Filament\Dashboard\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** The one look and behaviour of every customer dashboard table. */
final class TableStandard
{
    public static function apply(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->recordActionsColumnLabel(__('Actions'))
            // A count is shown only when a filter is on, and then it is part of the button's accessible name.
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->label(fn (): string => trim(__('Filter').' '.($table->getActiveFiltersCount() ?: '')))
                // Filament always sets the badge, "0" included; the class hides that one.
                ->extraAttributes(fn (): array => $table->getActiveFiltersCount() > 0 ? [] : ['class' => 'greplio-no-filters']))
            ->emptyStateHeading(self::emptyHeading($table))
            ->emptyStateDescription(self::emptyDescription($table))
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->persistSearchInSession()
            ->persistFiltersInSession()
            ->persistSortInSession();
    }

    /** "Nothing here yet" and "nothing matches your search" are different answers. */
    public static function emptyHeading(Table $table, ?string $nothingYet = null): Closure
    {
        return fn (): ?string => self::narrowed($table) ? __('No matches') : $nothingYet;
    }

    public static function emptyDescription(Table $table, Closure|string|null $nothingYet = null): Closure
    {
        return fn (): ?string => self::narrowed($table)
            ? __('Nothing matches your search or filters. Clear them to see everything.')
            : value($nothingYet);
    }

    private static function narrowed(Table $table): bool
    {
        return filled($table->getLivewire()->getTableSearch()) || $table->getActiveFiltersCount() > 0;
    }

    /**
     * A table over rows that are not database records: the same search, filters, sorting and paging.
     * A filter compares its value with the row field of the same name.
     *
     * @param  Closure(): Collection<string, array<string, mixed>>  $rows  authorized rows keyed by a stable key
     * @param  array<int, string>  $searchable  row fields the search box reads
     */
    public static function rows(Table $table, Closure $rows, array $searchable): Table
    {
        return self::apply($table)
            ->searchable($searchable !== [])
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection, ?array $filters, int $page, int|string $recordsPerPage) use ($rows, $searchable): LengthAwarePaginator {
                $found = $rows();

                if (filled($search)) {
                    $needle = Str::lower(trim($search));
                    $found = $found->filter(fn (array $row): bool => collect($searchable)
                        ->contains(fn (string $field): bool => str_contains(Str::lower((string) ($row[$field] ?? '')), $needle)));
                }

                foreach ((array) $filters as $field => $state) {
                    if (filled($value = $state['value'] ?? null)) {
                        $found = $found->filter(fn (array $row): bool => (string) ($row[$field] ?? '') === (string) $value);
                    }
                }

                if (filled($sortColumn)) {
                    // Unmeasured values stay at the end in either direction.
                    [$empty, $filled] = $found->partition(fn (array $row): bool => ($row[$sortColumn] ?? null) === null);
                    $found = $filled->sortBy($sortColumn, SORT_NATURAL | SORT_FLAG_CASE, $sortDirection === 'desc')->union($empty);
                }

                $perPage = (int) $recordsPerPage;
                $page = min($page, max(1, (int) ceil($found->count() / $perPage)));

                return new LengthAwarePaginator($found->forPage($page, $perPage), $found->count(), $perPage, $page);
            })
            ->resolveSelectedRecordsUsing(function (array $keys, bool $isTrackingDeselectedKeys, array $deselectedKeys) use ($rows): Collection {
                return $isTrackingDeselectedKeys ? $rows()->except($deselectedKeys) : $rows()->only($keys);
            });
    }
}
