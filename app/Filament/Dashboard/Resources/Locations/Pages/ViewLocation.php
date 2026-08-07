<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Services\Greplio\LocationInitialSetupSyncService;
use App\Services\Greplio\LocationSetupReadinessService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\View\View;

class ViewLocation extends ViewRecord
{
    protected static string $resource = LocationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('readiness')
                ->label(__('Setup readiness'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('gray')
                ->modalHeading(fn (): string => __('Setup readiness'))
                ->modalContent(function (): View {
                    $svc = app(LocationSetupReadinessService::class);
                    $result = $svc->check($this->record);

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
                ->modalContent(function (): View {
                    $svc = app(LocationInitialSetupSyncService::class);
                    $plan = $svc->plan($this->record);

                    return view('filament.dashboard.locations.initial-sync-plan', [
                        'plan' => $plan,
                    ]);
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close')),

            EditAction::make()
                ->visible(fn (): bool => auth()->user()?->can('update', $this->record) ?? false),
        ];
    }
}
