<?php

namespace App\Filament\Dashboard\Resources\ReputationSourceLocations\Pages;

use App\Filament\Dashboard\Resources\ReputationSourceLocations\ReputationSourceLocationResource;
use Filament\Resources\Pages\CreateRecord;

class CreateReputationSourceLocation extends CreateRecord
{
    protected static string $resource = ReputationSourceLocationResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = filament()->getTenant()?->id;

        return $data;
    }
}
