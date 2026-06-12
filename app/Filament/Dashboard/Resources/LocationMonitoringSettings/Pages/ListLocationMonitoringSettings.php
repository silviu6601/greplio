<?php

namespace App\Filament\Dashboard\Resources\LocationMonitoringSettings\Pages;

use App\Filament\Dashboard\Resources\LocationMonitoringSettings\LocationMonitoringSettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLocationMonitoringSettings extends ListRecords
{
    protected static string $resource = LocationMonitoringSettingResource::class;

    public function getSubheading(): ?string
    {
        return __('Control how Greplio monitors reviews, risks, and profile health for locations.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
