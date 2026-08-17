<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use App\Models\Location;
use App\Models\LocationInitialSetupSyncRun;
use App\Services\Greplio\LocationInitialSetupSyncService;
use App\Services\Greplio\LocationProviderActionService;
use App\Services\Greplio\LocationSetupReadinessService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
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
}
