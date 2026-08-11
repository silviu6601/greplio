<?php

namespace App\Filament\Dashboard\Resources\Subscriptions\Pages;

use App\Filament\Dashboard\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListSubscriptions extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'billing';

    protected static string $resource = SubscriptionResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Manage the active plan that controls your monitored location limit.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),

        ];
    }

    public function getView(): string
    {
        if ($this->getTableRecords()->count() === 0) {
            return 'filament.dashboard.resources.subscription-resource.pages.subscriptions';
        }

        return parent::getView();
    }
}
