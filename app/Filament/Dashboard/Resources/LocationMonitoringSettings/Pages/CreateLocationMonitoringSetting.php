<?php

namespace App\Filament\Dashboard\Resources\LocationMonitoringSettings\Pages;

use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateLocationMonitoringSetting extends CreateRecord
{
    protected static string $resource = LocationMonitoringSettingResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }
}
