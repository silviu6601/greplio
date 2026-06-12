<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAlertNotificationPreferences extends ListRecords
{
    protected static string $resource = AlertNotificationPreferenceResource::class;

    public function getSubheading(): ?string
    {
        return __('Choose where Greplio sends alerts, reminders, and reports.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
