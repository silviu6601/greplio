<?php

namespace App\Filament\Dashboard\Resources\LocationMonitoringSettings\Pages;

use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditLocationMonitoringSetting extends EditRecord
{
    protected static string $resource = LocationMonitoringSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
