<?php

namespace App\Filament\Admin\Resources\MarketingProductFacts\Pages;

use App\Filament\Admin\Resources\MarketingProductFacts\MarketingProductFactResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMarketingProductFacts extends ManageRecords
{
    protected static string $resource = MarketingProductFactResource::class;

    public function getSubheading(): ?string
    {
        return __('AI may only explain Greplio using facts verified against the current repository. Remove anything the product no longer does.');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
