<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;

class ListAlertNotificationDeliveries extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'notifications';

    protected static string $resource = AlertNotificationDeliveryResource::class;

    public function getSubheading(): ?string
    {
        return __('See Greplio alerts, delivery history, and important system updates.');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHeaderAction(),
        ];
    }
}
