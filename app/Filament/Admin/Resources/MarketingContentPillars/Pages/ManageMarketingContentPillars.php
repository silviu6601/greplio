<?php

namespace App\Filament\Admin\Resources\MarketingContentPillars\Pages;

use App\Filament\Admin\Resources\MarketingContentPillars\MarketingContentPillarResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMarketingContentPillars extends ManageRecords
{
    protected static string $resource = MarketingContentPillarResource::class;

    public function getSubheading(): ?string
    {
        return __('Greplio rotates these pillars so marketing does not become repetitive AI sludge.');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
