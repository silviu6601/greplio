<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts\Pages;

use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use Filament\Resources\Pages\ViewRecord;

class ViewGreplioAlert extends ViewRecord
{
    protected static string $resource = GreplioAlertResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
