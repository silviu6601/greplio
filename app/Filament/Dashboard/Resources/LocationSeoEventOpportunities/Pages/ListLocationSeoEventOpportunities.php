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
        return __('Find local events your business can mention in Google posts. Greplio never publishes automatically. Always review drafts before publishing.');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            EventOpportunityHelpHeader::class,
            EventOpportunityQueueSummary::class,
        ];
    }
}
