<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Support\TableStandard;
use App\Services\ContinuousIntelligence\MeasurementState;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

class MapRankings extends LocationPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'locations/{location}/rankings';

    protected string $view = 'filament.dashboard.location.rankings';

    #[Url]
    public string $keyword = '';

    public function getTitle(): string
    {
        return __('Google Maps Rankings');
    }

    public function getSubheading(): ?string
    {
        return __('Where you appear on Google Maps when customers near you search.');
    }

    /** @return array<int, string> */
    public function keywords(): array
    {
        return array_keys((array) ($this->observation()['ranking'] ?? []));
    }

    /** @return ?array<string, mixed> */
    public function scan(): ?array
    {
        $keywords = $this->keywords();
        $keyword = in_array($this->keyword, $keywords, true) ? $this->keyword : ($keywords[0] ?? null);

        return $keyword === null ? null : ['keyword' => $keyword, ...$this->observation()['ranking'][$keyword]];
    }

    /**
     * Earlier readings of the same search taken with the same settings, so they compare.
     *
     * @return array<int, array{at: string, top3: int, points: int}>
     */
    public function history(): array
    {
        $scan = $this->scan();
        if ($scan === null) {
            return [];
        }
        $fingerprint = $scan['configuration']['fingerprint'] ?? null;

        return $this->location()->weeklyManagerCycles()->whereNotNull('summary->intelligence')->latest('updated_at')->limit(30)->get()
            ->map(fn ($cycle): ?array => $cycle->summary['intelligence']['observation']['ranking'][$scan['keyword']] ?? null)
            ->filter(fn (?array $held): bool => $held !== null && ($held['configuration']['fingerprint'] ?? null) === $fingerprint && isset($held['observed_at']))
            ->unique('observed_at')
            ->map(function (array $held): array {
                $observed = collect(MeasurementState::observedPoints($held));

                return ['at' => $held['observed_at'], 'points' => $observed->count(),
                    'top3' => $observed->filter(fn (array $p): bool => ($p['position'] ?? null) !== null && $p['position'] <= 3)->count()];
            })
            ->sortByDesc('at')->values()->all();
    }

    public function table(Table $table): Table
    {
        return TableStandard::rows($table, fn (): Collection => collect($this->keywords())->mapWithKeys(function (string $keyword): array {
            $held = $this->observation()['ranking'][$keyword];
            $observed = collect(MeasurementState::observedPoints($held));
            $top = $observed->filter(fn (array $p): bool => ($p['position'] ?? null) !== null && $p['position'] <= 3)->count();

            return [md5($keyword) => [
                'keyword' => $keyword, 'top3' => $observed->isNotEmpty() ? $top : null, 'points' => $observed->count(), 'in_top' => $top > 0 ? 'yes' : 'no',
                'best' => $observed->whereNotNull('position')->min('position'), 'observed_at' => $observed->isNotEmpty() ? ($held['observed_at'] ?? null) : null,
            ]];
        }), ['keyword'])
            ->columns([
                TextColumn::make('keyword')->label(__('Search'))->weight('semibold')->wrap()->sortable()
                    ->description(fn (array $record): ?string => ($this->scan()['keyword'] ?? null) === $record['keyword'] ? __('Shown on the map below') : null),
                TextColumn::make('top3')->label(__('Top three'))->sortable()
                    ->placeholder(__('Not measured'))
                    ->formatStateUsing(fn (?int $state, array $record): string => $state === null ? __('Not measured') : __(':top of :total points', ['top' => $state, 'total' => $record['points']])),
                TextColumn::make('best')->label(__('Best position'))->sortable()->placeholder(__('Unknown'))
                    ->formatStateUsing(fn (?int $state, array $record): string => $state === null ? ($record['points'] > 0 ? __('Not shown') : __('Unknown')) : '#'.$state),
                TextColumn::make('observed_at')->label(__('Measured'))->date()->sortable()->placeholder(__('Not measured')),
            ])
            ->filters([
                SelectFilter::make('in_top')->label(__('In the top three'))->options(['yes' => __('Yes'), 'no' => __('No')]),
            ])
            ->recordActions([
                Action::make('show')->label(__('Show map'))->icon('heroicon-o-map')->link()
                    ->action(function (array $record): void {
                        $this->keyword = $record['keyword'];
                        $this->js("setTimeout(() => document.getElementById('map-grid')?.scrollIntoView(), 50)");
                    }),
            ])
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('No searches to map yet')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, __('They appear after the first analysis.')));
    }
}
