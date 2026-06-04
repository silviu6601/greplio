<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts\Pages;

use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use Filament\Resources\Pages\ListRecords;

class ListGreplioAlerts extends ListRecords
{
    protected static string $resource = GreplioAlertResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
