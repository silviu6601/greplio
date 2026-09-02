<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\GreplioVisual;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Services\Greplio\GoogleMediaLibraryService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditLocation extends EditRecord
{
    protected static string $resource = LocationResource::class;

    protected function afterSave(): void
    {
        $service = app(GoogleMediaLibraryService::class);
        foreach ($this->record->getMedia(GreplioVisual::COLLECTION_LOCATION_IMAGES) as $media) {
            $service->annotateExisting($media, GreplioVisual::MEDIA_GENERAL);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
