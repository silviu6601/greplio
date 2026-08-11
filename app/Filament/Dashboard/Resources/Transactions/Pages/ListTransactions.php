<?php

namespace App\Filament\Dashboard\Resources\Transactions\Pages;

use App\Filament\Dashboard\Resources\Transactions\TransactionResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListTransactions extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'billing';

    protected static string $resource = TransactionResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('View payment history and billing records.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),

        ];
    }
}
