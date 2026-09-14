<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use App\Models\Location;
use App\Models\LocationInitialSetupSyncRun;
use App\Models\LocationUserAssignment;
use App\Services\Greplio\Activation\LocationActivationSummaryService;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\LocationInitialSetupSyncService;
use App\Services\Greplio\LocationProviderActionService;
use App\Services\Greplio\LocationSetupReadinessService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\View\View;

class ViewLocation extends ViewRecord
{
    protected static string $resource = LocationResource::class;

    protected function getHeaderActions(): array
    {
        $record = Location::query()->findOrFail($this->getRecord()->getKey());

        return [
            Action::make('responsiblePerson')
                ->label(__('Responsible person'))
                ->icon(Heroicon::OutlinedUserCircle)
                ->color('gray')
                ->visible(fn (Location $record): bool => self::canManageLocationAssignments($record))
                ->modalHeading(__('Who is responsible for this location?'))
                ->modalDescription(__('This person receives alerts, tasks and reports for this location. Until you choose someone, the workspace owner is used.'))
                ->modalSubmitActionLabel(__('Save responsible person'))
                ->schema([
                    Select::make('user_id')
                        ->label(__('Team member'))
                        ->options(fn (): array => Filament::getTenant()
                            ->users()
                            ->orderBy('name')
                            ->pluck('name', 'users.id')
                            ->toArray())
                        ->searchable()
                        ->preload()
                        ->required(),
                    Checkbox::make('is_primary')
                        ->label(__('Primary responsible person'))
                        ->default(true),
                    Checkbox::make('receives_alerts')
                        ->label(__('Receives alerts'))
                        ->default(true),
                    Checkbox::make('receives_tasks')
                        ->label(__('Receives tasks'))
                        ->default(true),
                    Checkbox::make('receives_reports')
                        ->label(__('Receives reports'))
                        ->default(true),
                ])
                ->fillForm(function (Location $record): array {
                    $current = LocationUserAssignment::query()
                        ->where('tenant_id', $record->tenant_id)
                        ->where('location_id', $record->id)
                        ->orderByDesc('is_primary')
                        ->first();

                    return [
                        'user_id' => $current?->user_id,
                        'is_primary' => (bool) ($current?->is_primary ?? true),
                        'receives_alerts' => (bool) ($current?->receives_alerts ?? true),
                        'receives_tasks' => (bool) ($current?->receives_tasks ?? true),
                        'receives_reports' => (bool) ($current?->receives_reports ?? true),
                    ];
                })
                ->action(function (array $data, Location $record): void {
                    $tenant = Filament::getTenant();

                    if ($tenant === null || $record->tenant_id !== $tenant->id) {
                        return;
                    }

                    $assigned = app(LocationActivationSummaryService::class)->assignResponsiblePerson(
                        $tenant,
                        $record,
                        (int) ($data['user_id'] ?? 0),
                        [
                            'is_primary' => (bool) ($data['is_primary'] ?? false),
                            'receives_alerts' => (bool) ($data['receives_alerts'] ?? false),
                            'receives_tasks' => (bool) ($data['receives_tasks'] ?? false),
                            'receives_reports' => (bool) ($data['receives_reports'] ?? false),
                        ],
                    );

                    if (! $assigned) {
                        Notification::make()
                            ->title(__('That person is not part of this workspace.'))
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('Responsible person updated.'))
                        ->success()
                        ->send();

                    $this->record->refresh();
                }),
            Action::make('googleBusinessConnection')
                ->label(fn (Location $record): string => app(BundleGoogleBusinessConnectionService::class)->forLocation($record)['connected']
                    ? __('Manage Google Business connection')
                    : __('Connect Google Business'))
                ->icon(Heroicon::OutlinedLink)
                ->color(fn (Location $record): string => app(BundleGoogleBusinessConnectionService::class)->forLocation($record)['connected']
                    ? 'gray'
                    : 'primary')
                ->tooltip(fn (Location $record): string => app(BundleGoogleBusinessConnectionService::class)->forLocation($record)['connected']
                    ? __('View or refresh this location’s Bundle.social Google Business connection.')
                    : __('Connect this location’s Google Business Profile with Bundle.social.'))
                ->visible(fn (Location $record): bool => self::canManageGoogleBusinessConnection($record))
                ->url(fn (Location $record): string => LocationResource::getUrl(
                    'connect-google',
                    ['record' => $record],
                    true,
                    'dashboard',
                    tenant: Filament::getTenant(),
                )),
            Action::make('providerConnection')
                ->label(__('Provider connection'))
                ->icon(Heroicon::OutlinedLink)
                ->color('gray')
                ->modalHeading(fn (): string => __('Google Business setup'))
                ->modalContent(function () use ($record): View {
                    $setup = app(LocationProviderActionService::class)->forLocation($record);

                    return view('filament.dashboard.locations.provider-connection-health', [
                        'health' => $setup['health'],
                        'actions' => $setup['actions'],
                        'socialAccountsUrl' => SocialDestinationResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant()),
                    ]);
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close')),

            Action::make('readiness')
                ->label(__('Setup readiness'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('gray')
                ->modalHeading(fn (): string => __('Setup readiness'))
                ->modalContent(function () use ($record): View {
                    $svc = app(LocationSetupReadinessService::class);
                    $result = $svc->check($record);

                    return view('filament.dashboard.locations.readiness-checklist', [
                        'result' => $result,
                    ]);
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close')),

            Action::make('initialSync')
                ->label(__('Start initial setup sync'))
                ->icon(Heroicon::OutlinedPlay)
                ->color('success')
                ->modalHeading(fn (): string => __('Start initial setup sync'))
                ->modalDescription(__('This shows what setup steps can start for this location. No data is published to Google.'))
                ->modalContent(function () use ($record): View {
                    $svc = app(LocationInitialSetupSyncService::class);
                    $plan = $svc->plan($record);

                    return view('filament.dashboard.locations.initial-sync-plan', [
                        'plan' => $plan,
                    ]);
                })
                ->action(function () use ($record): void {
                    $svc = app(LocationInitialSetupSyncService::class);
                    $result = $svc->dispatch($record);
                    Notification::make()
                        ->title($result['started'] ? __('Sync started') : __('Cannot start'))
                        ->body($result['started']
                            ? __(':count jobs dispatched. Other steps run after sync completes.', ['count' => $result['dispatched']])
                            : __('Blocking readiness issues prevent sync.'))
                        ->{$result['started'] ? 'success' : 'danger'}()
                        ->send();
                })
                ->modalCancelActionLabel(__('Close')),

            Action::make('syncHistory')
                ->label(__('Setup sync history'))
                ->icon(Heroicon::OutlinedClock)
                ->color('gray')
                ->modalHeading(fn (): string => __('Setup sync history'))
                ->modalContent(function () use ($record): View {
                    $runs = LocationInitialSetupSyncRun::where('location_id', $record->id)
                        ->latest()
                        ->limit(10)
                        ->get();

                    return view('filament.dashboard.locations.sync-history', ['runs' => $runs]);
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close')),

            Action::make('syncStatus')
                ->label(__('Setup sync status'))
                ->icon(Heroicon::OutlinedInformationCircle)
                ->color('gray')
                ->modalHeading(fn (): string => __('Setup sync status'))
                ->modalContent(function () use ($record): View {
                    $run = $record->latestSetupSyncRun()->first();

                    return view('filament.dashboard.locations.sync-status', ['run' => $run, 'location' => $record]);
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close')),

            EditAction::make()
                ->visible(fn (): bool => auth()->user()?->can('update', $record) ?? false),
        ];
    }

    private static function canManageGoogleBusinessConnection(Location $record): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        );
    }

    private static function canManageLocationAssignments(Location $record): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        );
    }
}
