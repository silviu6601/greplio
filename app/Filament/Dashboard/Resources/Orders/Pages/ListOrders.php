<?php

namespace App\Filament\Dashboard\Resources\Orders\Pages;

use App\Constants\OrderStatus;
use App\Filament\Dashboard\Resources\Orders\OrderResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'billing';

    protected static string $resource = OrderResource::class;

    public function getSubheading(): ?string
    {
        return __('View purchases and billing orders for this workspace.');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHeaderAction(),

        ];
    }

    public function getTabs(): array
    {
        return [
            $this->getHowItWorksHeaderAction(),
            'all' => Tab::make(),
            'success' => Tab::make()
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', OrderStatus::SUCCESS)),
            'pending' => Tab::make()
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', OrderStatus::PENDING)),
            'failed' => Tab::make()
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', OrderStatus::FAILED)),
        ];
    }
}
