<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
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

            EditAction::make()
                ->visible(fn (): bool => auth()->user()?->can('update', $this->record) ?? false),
        ];
    }
}
