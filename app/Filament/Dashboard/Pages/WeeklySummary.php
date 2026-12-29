<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\TableStandard;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\WeeklyManagerCycle;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\WeeklyManager\WeeklyManagerService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

class WeeklySummary extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.dashboard.pages.weekly-summary';

    protected static ?string $slug = 'locations/{location}/weekly';

    public int $locationId = 0;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
    }

    public function getTitle(): string
    {
        return $this->hasIntelligence() ? __('Your AI Manager') : __('Weekly summary');
    }

    public function getSubheading(): ?string
    {
        return $this->hasIntelligence()
            ? __(':location: what I recommend to help you attract more customers, what I have prepared and what needs your answer.', ['location' => $this->location()->name])
            : __('What Greplio checked, prepared and still needs from you this week.');
    }

    /**
     * @return Collection<int, WeeklyManagerCycle>
     */
    public function cycles(): Collection
    {
        // One summary per week: a second run the same week is not another week of history.
        return $this->location()->weeklyManagerCycles()->latest('finished_at')->limit(60)->get()
            ->unique(fn (WeeklyManagerCycle $cycle): string => (string) ($cycle->summary['period_start'] ?? $cycle->period_key))->take(12)->values();
    }

    public function table(Table $table): Table
    {
        $priorities = ['high' => [__('High'), 'warning'], 'medium' => [__('Medium'), 'info'], 'low' => [__('Low'), 'gray']];

        return TableStandard::rows($table, fn (): Collection => $this->growthOpportunities()->mapWithKeys(function (array $row) use ($priorities): array {
            $item = $row['model'];

            return [(string) $item->id => [
                'id' => $item->id, 'title' => $item->title, 'summary' => $item->summary,
                'priority' => array_key_exists($item->priority, $priorities) ? $item->priority : 'low',
                'rank' => ['high' => 1, 'medium' => 2][$item->priority] ?? 3,
                'state' => $row['status']['state'], 'state_label' => $row['status']['label'], 'follow_up' => $row['status']['follow_up'],
            ]];
        }), ['title', 'summary', 'state_label'])
            ->columns([
                TextColumn::make('title')->label(__('Opportunity'))->weight('semibold')->wrap()->sortable()->description(fn (array $record): string => $record['summary']),
                TextColumn::make('rank')->label(__('Priority'))->badge()->sortable()
                    ->formatStateUsing(fn (array $record): string => $priorities[$record['priority']][0])
                    ->color(fn (array $record): string => $priorities[$record['priority']][1]),
                TextColumn::make('state_label')->label(__('Status'))->badge()->sortable()->wrap()
                    ->color(fn (array $record): string => match ($record['state']) {
                        'needs_confirmation', 'confirm_first', 'review', 'prepared', 'proposed' => 'primary', 'approved', 'verified' => 'success', 'failed' => 'danger', default => 'gray'
                    }),
                TextColumn::make('follow_up')->label(__('Check again'))->date()->sortable()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('priority')->label(__('Priority'))->options(collect($priorities)->map(fn (array $p): string => $p[0])->all()),
                SelectFilter::make('state')->label(__('Status'))
                    ->options(fn (): array => $this->growthOpportunities()->mapWithKeys(fn (array $row): array => [$row['status']['state'] => $row['status']['label']])->all()),
            ])
            ->recordActions([
                Action::make('review')->label(__('Review'))->icon('heroicon-o-eye')->link()
                    ->slideOver()->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                    ->modalHeading(fn (array $record): string => $record['title'])
                    ->modalContent(fn (array $record): View => $this->opportunityDetails($record['id'])),
            ])
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('No opportunities to show')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, fn (): string => $this->growthOpportunities()->isEmpty()
                ? __('No opportunity is supported by the current evidence.')
                : __('Change the search or filters.')));
    }

    /** The same details for a next action, whichever page of the table holds it. */
    public function reviewOpportunityAction(): Action
    {
        return Action::make('reviewOpportunity')
            ->slideOver()->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
            ->modalHeading(fn (array $arguments): string => (string) $this->opportunityRow((int) $arguments['id'])['model']->title)
            ->modalContent(fn (array $arguments): View => $this->opportunityDetails((int) $arguments['id']));
    }

    private function opportunityDetails(int $id): View
    {
        return view('filament.dashboard.pages.partials.opportunity-details', [
            'row' => $this->opportunityRow($id), 'location' => $this->location(), 'manage' => $this->canManage($this->location()),
        ]);
    }

    /** @return array{model: GrowthOpportunity, prepared: ?array, status: array} */
    private function opportunityRow(int $id): array
    {
        return $this->growthOpportunities()->first(fn (array $row): bool => $row['model']->id === $id) ?? abort(404);
    }

    public function runCycle(): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);
        app(WeeklyManagerService::class)->run($location, 'manual');
        Notification::make()->title(__('This week’s summary is ready.'))->success()->send();
    }

    public function hasIntelligence(): bool
    {
        return app(ContinuousIntelligenceService::class)->sourceReport($this->location()) !== null;
    }

    /** @return ?array<string, mixed> the newest check's result */
    protected function intelligence(): ?array
    {
        return app(ContinuousIntelligenceService::class)->latest($this->location());
    }

    /** @return Collection<int, array{model: GrowthOpportunity, prepared: ?array, status: array}> */
    public function growthOpportunities(): Collection
    {
        $location = $this->location();
        $service = app(ContinuousIntelligenceService::class);

        return $service->opportunities($location)->map(fn (GrowthOpportunity $row): array => [
            'model' => $row,
            'prepared' => $service->prepared($location, $row),
            'status' => $service->status($location, $row),
        ])->toBase();
    }

    public function monitoringPaused(): bool
    {
        return app(ContinuousIntelligenceService::class)->paused($this->location());
    }

    public function togglePause(): void
    {
        $service = app(ContinuousIntelligenceService::class);
        $location = $this->location();
        $service->setPaused($location, auth()->user(), ! $service->paused($location));
    }

    public function answer(int $opportunityId, string $decision): void
    {
        app(ContinuousIntelligenceService::class)->answer($this->location(), auth()->user(), $opportunityId, $decision);
        app(WeeklyManagerService::class)->run($this->location(), 'manual');
        Notification::make()->title(__('Thank you. Your answer is saved.'))->success()->send();
    }

    /** Hands a confirmed service to the existing profile-change approval flow. */
    public function prepareChange(int $opportunityId): void
    {
        $location = $this->location();
        $opportunity = app(ContinuousIntelligenceService::class)->opportunities($location)->firstWhere('id', $opportunityId) ?? abort(404);

        try {
            app(GrowthActionBridge::class)->prepareService($location, auth()->user(), $opportunity);
            Notification::make()->title(__('The profile change is waiting in your approvals.'))->success()->send();
        } catch (ProfileOptimizationException $exception) {
            Notification::make()->title($exception->getMessage())->warning()->send();
        }
    }

    public function decide(int $opportunityId, bool $approve): void
    {
        app(ContinuousIntelligenceService::class)->decide($this->location(), auth()->user(), $opportunityId, $approve);
        Notification::make()->title($approve ? __('Approved. Nothing has been published to Google.') : __('Declined.'))->success()->send();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManage(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }
}
