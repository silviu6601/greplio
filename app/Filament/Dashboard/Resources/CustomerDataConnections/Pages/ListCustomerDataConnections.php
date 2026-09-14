<?php

namespace App\Filament\Dashboard\Resources\CustomerDataConnections\Pages;

use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListCustomerDataConnections extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'customer_data_sources';

    protected static string $resource = CustomerDataConnectionResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Feed Greplio legitimate customer/visit data continuously. The token shown once at creation is the only credential your source needs.'));
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
