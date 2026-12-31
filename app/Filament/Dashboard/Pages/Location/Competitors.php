<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Support\TableStandard;
use App\Services\ContinuousIntelligence\CompetitorProfiles;
use App\Services\ContinuousIntelligence\MeasurementState;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

class Competitors extends LocationPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'locations/{location}/competitors';

    protected string $view = 'filament.dashboard.location.competitors';

    public function getTitle(): string
    {
        return __('Competitor Intelligence');
    }

    public function getSubheading(): ?string
    {
        return __('Businesses customers see when they could be seeing you.');
    }

    /** @return array<string, array<string, mixed>> */
    public function competitors(): array
    {
        return array_slice(app(CompetitorProfiles::class)->ranked((array) ($this->observation()['competitors'] ?? [])), 0, 10, true);
    }

    /** @return array<int, array<string, mixed>> */
    public function gaps(): array
    {
        return (array) ($this->observation()['competitor_gaps'] ?? []);
    }

    public function table(Table $table): Table
    {
        return TableStandard::rows($table, fn (): Collection => collect(app(CompetitorProfiles::class)->ranked((array) ($this->observation()['competitors'] ?? [])))
            ->map(function (array $rival): array {
                $seen = count(array_filter($rival['visibility'] ?? []));
                $measuredMap = collect((array) ($this->observation()['ranking'] ?? []))->contains(
                    fn (array $scan): bool => MeasurementState::isMeasured($scan),
                );

                return [...$rival, 'rating' => $rival['rating'] ?? null, 'reviews' => $rival['reviews'] ?? null,
                    'seen' => $measuredMap ? $seen : null, 'in_top' => $seen > 0 ? 'yes' : 'no',
                    'comparable' => (bool) ($rival['comparable'] ?? false)];
            })
            ->keyBy(function (array $rival): string {
                if (filled($rival['place_id'] ?? null)) {
                    return (string) $rival['place_id'];
                }
                if (filled($rival['cid'] ?? null)) {
                    return 'cid:'.$rival['cid'];
                }

                return md5($rival['name']);
            }), ['name'])
            ->columns([
                TextColumn::make('name')->label(__('Business'))->weight('semibold')->wrap()->sortable(),
                TextColumn::make('comparable')->label(__('Comparison'))->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? __('Competitor') : __('Seen in results'))
                    ->color(fn (bool $state): string => $state ? 'danger' : 'gray'),
                TextColumn::make('rating')->label(__('Rating'))->sortable()->placeholder(__('Not observed'))->suffix(' ★'),
                TextColumn::make('reviews')->label(__('Reviews'))->numeric()->sortable()->placeholder(__('Not observed')),
                TextColumn::make('seen')->label(__('Top 3 searches'))->numeric()->sortable()->placeholder(__('Not measured')),
                TextColumn::make('categories')->label(__('Categories'))->wrap()->placeholder(__('Not observed'))
                    ->getStateUsing(fn (array $record): ?string => ($record['categories'] ?? []) ? implode(', ', array_slice($record['categories'], 0, 3)) : null),
            ])
            ->filters([
                SelectFilter::make('in_top')->label(__('In the top three'))->options(['yes' => __('Yes'), 'no' => __('No')]),
            ])
            ->recordActions([
                Action::make('details')->label(__('Details'))->icon('heroicon-o-eye')->link()
                    ->slideOver()->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                    ->modalHeading(fn (array $record): string => $record['name'])
                    ->modalContent(fn (array $record): View => view('filament.dashboard.location.partials.competitor-details', ['competitor' => $record])),
            ])
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('No competitors yet')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, __('They appear after the first analysis.')));
    }
}
