<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListAlertNotificationDeliveries extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'notifications';

    protected static string $resource = AlertNotificationDeliveryResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('See Greplio alerts, delivery history, and important system updates.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
        ];
    }
}
