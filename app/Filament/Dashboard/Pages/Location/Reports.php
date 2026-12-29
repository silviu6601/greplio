<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Support\TableStandard;
use App\Models\WeeklyManagerCycle;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\MonthlyManager\MonthlyPerformanceReportService;
use App\Services\Prospects\ProspectReportAccessService;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Reports extends LocationPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'locations/{location}/reports';

    protected string $view = 'filament.dashboard.location.reports';

    public function getTitle(): string
    {
        return __('Reports');
    }

    public function getSubheading(): ?string
    {
        return __('What was done for this business, month by month and week by week.');
    }

    /** @return array<string, mixed> */
    public function month(): array
    {
        return app(MonthlyPerformanceReportService::class)->report($this->location());
    }

    public function hasGrowthReport(): bool
    {
        $report = app(ContinuousIntelligenceService::class)->sourceReport($this->location());

        return $report !== null && app(ProspectReportAccessService::class)->claimed(auth()->user())->contains($report->id);
    }

    public function table(Table $table): Table
    {
        $results = ['clear' => [__('All clear'), 'success'], 'attention' => [__('Needs attention'), 'warning']];

        return TableStandard::rows($table, fn (): Collection => $this->weeks(), [])
            ->columns([
                TextColumn::make('week')->label(__('Week of'))->date()->sortable()->placeholder(__('Unknown'))->weight('semibold'),
                TextColumn::make('result')->label(__('Result'))->badge()->sortable()
                    ->formatStateUsing(fn (string $state): string => $results[$state][0])->color(fn (string $state): string => $results[$state][1]),
                TextColumn::make('unanswered')->label(__('Unanswered reviews'))->numeric()->sortable()->placeholder(__('Not read')),
                TextColumn::make('completed')->label(__('Completed actions'))->numeric()->sortable(),
                TextColumn::make('checked_at')->label(__('Checked'))->dateTime('M j, Y g:i A')->sortable()->placeholder(__('Unknown')),
            ])
            ->filters([
                SelectFilter::make('result')->label(__('Result'))->options(collect($results)->map(fn (array $r): string => $r[0])->all()),
            ])
            ->recordActions([
                Action::make('open')->label(__('Open'))->icon('heroicon-o-eye')->link()
                    ->slideOver()->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                    ->modalHeading(fn (array $record): string => __('Weekly summary'))
                    ->modalContent(fn (array $record): View => view('filament.dashboard.pages.partials.week-details', ['week' => $record])),
            ])
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('No weekly summary yet')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, __('The first one appears after a weekly check.')));
    }

    /** @return Collection<string, array<string, mixed>> one row per week, newest first */
    private function weeks(): Collection
    {
        return $this->location()->weeklyManagerCycles()->latest('finished_at')->limit(260)->get()
            ->unique(fn (WeeklyManagerCycle $cycle): string => (string) ($cycle->summary['period_start'] ?? $cycle->period_key))
            ->mapWithKeys(fn (WeeklyManagerCycle $cycle): array => [(string) $cycle->id => [
                'week' => ($cycle->summary['period_start'] ?? null) ? Carbon::parse($cycle->summary['period_start'])->toDateString() : null,
                'result' => ($cycle->summary['quiet'] ?? false) ? 'clear' : 'attention',
                'unanswered' => $cycle->summary['reviews']['unanswered'] ?? null,
                'total' => $cycle->summary['reviews']['total_imported'] ?? 0,
                'completed' => $cycle->summary['completed_actions_this_week'] ?? 0,
                'attention' => (array) ($cycle->summary['attention'] ?? []),
                'checked_at' => $cycle->finished_at?->toDateTimeString(),
            ]]);
    }
}
