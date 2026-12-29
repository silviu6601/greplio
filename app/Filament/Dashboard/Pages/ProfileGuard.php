<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Support\TableStandard;
use App\Models\Location;
use App\Models\ProfileGuardScan;
use App\Services\LocationAccessService;
use App\Services\ProfileGuard\ProfileGuardService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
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

class ProfileGuard extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.dashboard.pages.profile-guard';

    protected static ?string $slug = 'locations/{location}/guard';

    public int $locationId = 0;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $this->location();
    }

    public function getTitle(): string
    {
        return __('Profile Protection');
    }

    public function getSubheading(): ?string
    {
        return __('I watch for unexpected changes and policy risks. I never change your profile automatically.');
    }

    public function latestScan(): ?ProfileGuardScan
    {
        return $this->location()->profileGuardScans()->latest()->first();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManageLocation(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    public function table(Table $table): Table
    {
        $statuses = ['open' => [__('Open'), 'warning'], 'resolved' => [__('Resolved'), 'success'], 'snoozed' => [__('Snoozed'), 'gray'], 'dismissed' => [__('Dismissed'), 'gray']];
        $severities = ['high' => __('High'), 'medium' => __('Medium'), 'low' => __('Low'), 'info' => __('Information')];
        $openToMe = fn (array $record): bool => $record['status'] === 'open' && $this->canManageLocation($this->location());

        return TableStandard::rows($table, fn (): Collection => $this->findings(), ['title', 'recommended_action'])
            ->columns([
                TextColumn::make('title')->label(__('Finding'))->weight('semibold')->wrap()->sortable(),
                TextColumn::make('severity')->label(__('Severity'))->badge()->sortable()
                    ->formatStateUsing(fn (string $state): string => $severities[$state] ?? ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        'high', 'critical' => 'danger', 'medium' => 'warning', default => 'gray'
                    }),
                TextColumn::make('status')->label(__('Status'))->badge()->sortable()
                    ->formatStateUsing(fn (string $state): string => $statuses[$state][0] ?? ucfirst(str_replace('_', ' ', $state)))
                    ->color(fn (string $state): string => $statuses[$state][1] ?? 'gray'),
                TextColumn::make('recommended_action')->label(__('Next review step'))->wrap()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('severity')->label(__('Severity'))
                    ->options(fn (): array => $this->findings()->mapWithKeys(fn (array $row): array => [$row['severity'] => $severities[$row['severity']] ?? ucfirst($row['severity'])])->all()),
                SelectFilter::make('status')->label(__('Status'))->options(collect($statuses)->map(fn (array $s): string => $s[0])->all()),
            ])
            ->recordActions([
                Action::make('resolve')->label(__('Confirm / resolve'))->icon('heroicon-o-check')->link()
                    ->visible($openToMe)->action(fn (array $record) => $this->resolveFinding($record['type'])),
                Action::make('details')->label(__('Details'))->icon('heroicon-o-eye')->link()->color('gray')
                    ->slideOver()->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                    ->modalHeading(fn (array $record): string => $record['title'])
                    ->modalContent(fn (array $record): View => view('filament.dashboard.pages.partials.finding-details', ['finding' => $record])),
                ActionGroup::make([
                    Action::make('snooze')->label(__('Snooze'))->icon('heroicon-o-clock')
                        ->visible($openToMe)->action(fn (array $record) => $this->snoozeFinding($record['type'])),
                    Action::make('dismiss')->label(__('Dismiss'))->icon('heroicon-o-x-mark')->color('danger')->requiresConfirmation()
                        ->visible($openToMe)->action(fn (array $record) => $this->dismissFinding($record['type'])),
                ])->label(__('More actions')),
            ])
            ->toolbarActions([
                BulkAction::make('snoozeSelected')->label(__('Snooze'))->icon('heroicon-o-clock')->deselectRecordsAfterCompletion()
                    ->visible(fn (): bool => $this->canManageLocation($this->location()))
                    ->action(fn (Collection $records) => $records->where('status', 'open')->each(fn (array $record) => $this->snoozeFinding($record['type']))),
            ])
            ->checkIfRecordIsSelectableUsing(fn (array $record): bool => $record['status'] === 'open')
            ->emptyStateHeading(TableStandard::emptyHeading($table, __('Nothing to review')))
            ->emptyStateDescription(TableStandard::emptyDescription($table, fn (): string => $this->findings()->isEmpty()
                ? __('No current policy or profile-integrity issue requires action.')
                : __('Change the search or filters.')));
    }

    /** @return Collection<string, array<string, mixed>> */
    private function findings(): Collection
    {
        $scan = $this->latestScan();

        return collect($scan?->findings ?? [])->mapWithKeys(fn (array $finding): array => [$finding['type'] => [
            ...$finding,
            'recommended_action' => $finding['recommended_action'] ?? null,
            'severity' => (string) ($finding['severity'] ?? 'info'),
            'status' => $scan->resolutions[$finding['type']]['status'] ?? 'open',
        ]]);
    }

    public function requestScan(): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);

        try {
            app(ProfileGuardService::class)->request($location, 'manual');
            Notification::make()->title(__("I'm checking the profile guard again."))->success()->send();
        } catch (\Throwable) {
            Notification::make()->title(__("I couldn't start the profile guard yet."))->danger()->send();
        }
    }

    public function resolveFinding(string $type): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        $scan = $this->latestScan();
        abort_if($scan === null, 404);
        app(ProfileGuardService::class)->resolve($scan, $type);
        Notification::make()->title(__('Finding resolved.'))->success()->send();
    }

    public function snoozeFinding(string $type): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        $scan = $this->latestScan();
        abort_if($scan === null, 404);
        app(ProfileGuardService::class)->snooze($scan, $type);
        Notification::make()->title(__('Finding snoozed.'))->success()->send();
    }

    public function dismissFinding(string $type): void
    {
        $location = $this->location();
        abort_unless($this->canManageLocation($location), 403);
        $scan = $this->latestScan();
        abort_if($scan === null, 404);
        app(ProfileGuardService::class)->dismiss($scan, $type, 'Dismissed by the location manager.');
        Notification::make()->title(__('Finding dismissed.'))->success()->send();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolutionFor(array $finding): ?array
    {
        $scan = $this->latestScan();

        return $scan?->resolutions[$finding['type']] ?? null;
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
