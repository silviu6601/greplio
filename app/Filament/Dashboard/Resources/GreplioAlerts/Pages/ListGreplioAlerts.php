<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts\Pages;

use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListGreplioAlerts extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'alerts';

    protected static string $resource = GreplioAlertResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('See reputation and operations alerts that need attention.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(), ];
    }
}
