<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;

class ListLocationSeoEventOpportunities extends ListRecords
{
    protected static string $resource = LocationSeoEventOpportunityResource::class;

    public function mount(): void
    {
        $tenant = Filament::getTenant();
        $path = $tenant
            ? "/dashboard/{$tenant->uuid}/local-event-post-ideas-page"
            : '/dashboard/local-event-post-ideas-page';

        $this->redirect($path, navigate: false);
    }

    public function getSubheading(): ?string
    {
        return __('');
    }

    protected function getHeaderWidgets(): array
    {
        return [];
    }
}
