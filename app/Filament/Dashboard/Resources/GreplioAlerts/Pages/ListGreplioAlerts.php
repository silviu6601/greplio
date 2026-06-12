<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts\Pages;

use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use Filament\Resources\Pages\ListRecords;

class ListGreplioAlerts extends ListRecords
{
    protected static string $resource = GreplioAlertResource::class;

    public function getSubheading(): ?string
    {
        return __('See reputation and operations alerts that need attention.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
