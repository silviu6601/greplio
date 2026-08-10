<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAlertNotificationPreferences extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'notification_preferences';

    protected static string $resource = AlertNotificationPreferenceResource::class;

    public function getSubheading(): ?string
    {
        return __('Choose where Greplio sends alerts, reminders, and reports.');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHeaderAction(),
            CreateAction::make(),
        ];
    }
}
