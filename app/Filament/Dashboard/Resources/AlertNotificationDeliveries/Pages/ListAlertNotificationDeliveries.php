<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use Filament\Resources\Pages\ListRecords;

class ListAlertNotificationDeliveries extends ListRecords
{
    protected static string $resource = AlertNotificationDeliveryResource::class;

    public function getSubheading(): ?string
    {
        return __('See Greplio alerts, delivery history, and important system updates.');
    }
}
