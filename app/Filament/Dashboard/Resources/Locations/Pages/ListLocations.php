<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Services\Greplio\DataForSeoConnectionCheckService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListLocations extends ListRecords
{
    protected static string $resource = LocationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkDataForSeoConnection')
                ->label(__('Check DataForSEO Connection'))
                ->icon('heroicon-o-signal')
                ->action(function (DataForSeoConnectionCheckService $connectionCheckService): void {
                    $result = $connectionCheckService->check();
                    $notification = Notification::make();

                    ($result['ok'] ? $notification->success() : $notification->warning())
                        ->title($result['title'])
                        ->body($result['message'])
                        ->send();
                }),
            Action::make('addLocationFromGoogle')
                ->label(__('Add Location from Google'))
                ->icon('heroicon-o-map-pin')
                ->url(LocationResource::getUrl('add-from-google'))
                ->visible(fn (): bool => LocationResource::canCreate()),
            CreateAction::make(),
        ];
    }
}
