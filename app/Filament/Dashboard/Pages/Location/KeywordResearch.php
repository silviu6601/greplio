<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Support\TableStandard;
use App\Services\ContinuousIntelligence\KeywordLifecycle;
use App\Services\ContinuousIntelligence\MeasurementState;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class KeywordResearch extends LocationPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'locations/{location}/keywords';

    protected string $view = 'filament.dashboard.location.keywords';

    public function getTitle(): string
    {
        return __('Keyword Research');
    }

    public function getSubheading(): ?string
    {
        return __('What people search for when they need a business like yours, and where you can be seen more.');
    }

    /** @return array<string, mixed> the effective research market for this business */
    public function market(): array
    {
        return (array) ($this->observation()['market'] ?? []);
    }

    /** @return array<string, array<int, array<string, mixed>>> searches by what they need next */
    public function groups(): array
    {
        $observation = $this->observation();
        if ($observation === []) {
            return [];
        }
        $lifecycle = app(KeywordLifecycle::class);
        $demand = collect((array) ($observation['demand'] ?? []))->keyBy('keyword');
        $rows = collect($lifecycle->rows($observation))->keyBy('keyword');

        foreach ($demand as $keyword => $row) {
            if (! $rows->has($keyword)) {
                $rows[$keyword] = ['keyword' => $keyword, 'volume' => $row['volume'], ...$lifecycle->state([
                    'keyword' => $keyword, 'volume' => $row['volume'], 'confirmed' => ($row['group'] ?? null) !== 'confirm',
                    'demand_checked_at' => $observation['demand_at'] ?? null,
                ], $observation)];
            }
        }

        // A measured Maps search must never disappear just because it has no current discovery or
        // demand row. Ranking, pending and unavailable searches join the same customer-facing list.
        foreach (array_keys((array) ($observation['ranking'] ?? [])) as $keyword) {
            if (! $rows->has($keyword)) {
                $held = $observation['ranking'][$keyword];
                $rows[$keyword] = ['keyword' => $keyword, 'volume' => $demand[$keyword]['volume'] ?? null, ...$lifecycle->state([
                    'keyword' => $keyword, 'volume' => $demand[$keyword]['volume'] ?? null, 'confirmed' => true, 'quality' => 'credible',
                ], $observation), 'observed_at' => $held['observed_at'] ?? null];
            }
        }
        foreach (array_keys((array) ($observation['pending_measurements'] ?? [])) as $keyword) {
            $rows[$keyword] ??= ['keyword' => $keyword, 'volume' => null, 'state' => KeywordLifecycle::AWAITING_MAP, 'reason' => null, 'intent' => 'local service discovery'];
        }
        foreach ((array) ($observation['unavailable'] ?? []) as $keyword) {
            $rows[(string) $keyword] ??= ['keyword' => (string) $keyword, 'volume' => null, 'state' => KeywordLifecycle::AWAITING_MAP, 'reason' => null, 'intent' => 'local service discovery', 'unavailable' => true];
        }

        $group = fn (string $state): string => match ($state) {
            KeywordLifecycle::ACTIONABLE => 'weak',
            KeywordLifecycle::MONITORING => 'strong',
            KeywordLifecycle::MEASURED => 'measured',
            KeywordLifecycle::NEEDS_CONFIRMATION => 'confirm',
            KeywordLifecycle::DISCOVERED => 'discovered',
            KeywordLifecycle::REJECTED => 'excluded',
            default => 'unmeasured',
        };

        return $rows->values()->map(function (array $row) use ($demand, $observation): array {
            $scan = $observation['ranking'][$row['keyword']] ?? null;
            $mapped = $scan !== null && MeasurementState::isMeasured($scan);
            $pending = isset($observation['pending_measurements'][$row['keyword']]);
            $unavailable = (bool) ($row['unavailable'] ?? false);

            return [
                ...$row,
                'trend' => $demand[$row['keyword']]['trend'] ?? null,
                'top3' => $mapped ? MeasurementState::within($scan, 3) : ($demand[$row['keyword']]['top3'] ?? null),
                'points' => $mapped ? MeasurementState::usablePoints($scan) : ($demand[$row['keyword']]['total'] ?? null),
                'mapped' => $mapped,
                'measurement_status' => $mapped ? 'measured' : ($pending ? 'pending' : ($unavailable ? 'unavailable' : (($scan['observed_at'] ?? null) !== null ? 'attempted' : null))),
            ];
        })->sortByDesc(fn (array $row): int => (($row['mapped'] ?? false) ? 1_000_000_000 : 0) + (int) ($row['volume'] ?? -1))
            ->groupBy(fn (array $row): string => $group($row['state']))->map->values()->map->all()->all();
    }

    public function table(Table $table): Table
    {
        $states = [
            'weak' => [__('Be seen more'), __('Often outside the top three on the map.'), 'warning'],
            'confirm' => [__('Needs your answer'), __('I work on these once you confirm you offer them.'), 'primary'],
            'strong' => [__('Showing well'), __('I keep watching these.'), 'success'],
            'measured' => [__('Measured'), __('Your map position is measured.'), 'gray'],
            'unmeasured' => [__('Not checked yet'), __('Map position not measured.'), 'gray'],
            'discovered' => [__('New idea'), __('Not sure about these yet.'), 'gray'],
            'excluded' => [__('Left out'), __('Does not fit your business.'), 'gray'],
        ];
        $trends = ['higher lately' => __('Higher lately'), 'steady' => __('Steady'), 'lower lately' => __('Lower lately')];

        return TableStandard::rows($table, fn (): Collection => collect($this->groups())
            ->flatMap(fn (array $rows, string $group): array => collect($rows)->map(fn (array $row): array => [...$row, 'status' => $group])->all())
            ->keyBy(fn (array $row): string => md5($row['keyword']))
            ->sortByDesc(fn (array $row): int => (($row['mapped'] ?? false) ? 1_000_000_000 : 0) + (int) ($row['volume'] ?? -1)), ['keyword'])
            ->columns([
                TextColumn::make('keyword')->label(__('Search'))->weight('semibold')->wrap()->sortable()
                    ->description(fn (array $record): ?string => ($record['reason'] ?? null) ? __($record['reason']) : null),
                TextColumn::make('volume')->label(__('Searches per month'))->numeric()->sortable()->placeholder(__('Not measured')),
                TextColumn::make('trend')->label(__('Trend'))->formatStateUsing(fn (string $state): string => $trends[$state] ?? ucfirst($state))->placeholder('—'),
                TextColumn::make('top3')->label(__('Top three on the map'))->sortable()->placeholder(__('Not checked'))
                    ->getStateUsing(fn (array $record): ?int => $record['mapped'] && $record['points'] ? (int) $record['top3'] : null)
                    ->formatStateUsing(fn (int $state, array $record): string => __(':top of :total points', ['top' => $state, 'total' => $record['points']])),
                TextColumn::make('status')->label(__('Status'))->badge()->color(fn (string $state): string => $states[$state][2])
                    ->formatStateUsing(fn (string $state): string => $states[$state][0])->tooltip(fn (string $state): string => $states[$state][1]),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->options(collect($states)->map(fn (array $s): string => $s[0])->all()),
                SelectFilter::make('trend')->label(__('Trend'))->options($trends),
            ])
            ->recordActions([
                Action::make('map')->label(__('See map'))->icon('heroicon-o-map')->link()
                    ->visible(fn (array $record): bool => (bool) $record['mapped'])
                    ->url(fn (array $record): string => MapRankings::getUrl(['location' => $this->locationId, 'keyword' => $record['keyword']])),
            ])
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('No searches yet')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, __('They appear after the first analysis.')));
    }
}
