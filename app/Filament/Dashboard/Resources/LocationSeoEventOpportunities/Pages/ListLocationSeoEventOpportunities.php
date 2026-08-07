<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Widgets\EventOpportunityHelpHeader;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Widgets\EventOpportunityQueueSummary;
use Filament\Resources\Pages\ListRecords;

class ListLocationSeoEventOpportunities extends ListRecords
{
    protected static string $resource = LocationSeoEventOpportunityResource::class;

    public function getSubheading(): ?string
    {
        return __('Review local event-inspired Google post drafts. Greplio never publishes automatically.');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            EventOpportunityHelpHeader::class,
            EventOpportunityQueueSummary::class,
        ];
    }
}
