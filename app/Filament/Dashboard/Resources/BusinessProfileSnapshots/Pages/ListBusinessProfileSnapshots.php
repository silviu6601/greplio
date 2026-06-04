<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Pages;

use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListBusinessProfileSnapshots extends ListRecords
{
    protected static string $resource = BusinessProfileSnapshotResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncBusinessProfileNow')
                ->label(__('Sync Business Profile Now'))
                ->schema([
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => Location::query()
                            ->where('tenant_id', Filament::getTenant()->id)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->toArray())
                        ->searchable()
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $location = Location::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->findOrFail($data['location_id']);

                    DataForSeoBusinessProfileSyncJob::dispatch(
                        $location->id,
                        $this->bestIdentityId($location),
                    );

                    Notification::make()
                        ->success()
                        ->title(__('Business profile sync queued'))
                        ->send();
                }),
        ];
    }

    private function bestIdentityId(Location $location): ?int
    {
        return ExternalLocationIdentity::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->where('location_id', $location->id)
            ->orderByRaw('CASE WHEN cid IS NOT NULL THEN 0 WHEN place_id IS NOT NULL THEN 1 ELSE 2 END')
            ->value('id');
    }
}
