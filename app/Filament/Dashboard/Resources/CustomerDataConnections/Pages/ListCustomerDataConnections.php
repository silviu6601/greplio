<?php

namespace App\Filament\Dashboard\Resources\CustomerDataConnections\Pages;

use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCustomerDataConnections extends ListRecords
{
    protected static string $resource = CustomerDataConnectionResource::class;

    public function getSubheading(): ?string
    {
        return __('Feed Greplio legitimate customer/visit data continuously. The token shown once at creation is the only credential your source needs.');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
