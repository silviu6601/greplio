<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use Filament\Resources\Pages\ListRecords;

class ListLocationSeoEventOpportunities extends ListRecords
{
    protected static string $resource = LocationSeoEventOpportunityResource::class;

    public function getSubheading(): ?string
    {
        return __('Track local SEO opportunities and profile improvement ideas by location.');
    }
}
