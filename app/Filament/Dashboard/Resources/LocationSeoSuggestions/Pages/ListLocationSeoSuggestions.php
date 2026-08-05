<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages;

use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets\LocationSeoActionQueueSummary;
use Filament\Resources\Pages\ListRecords;

class ListLocationSeoSuggestions extends ListRecords
{
    protected static string $resource = LocationSeoSuggestionResource::class;

    public function getSubheading(): ?string
    {
        return __('Review suggested Google profile improvements. Confirm accuracy before publishing.');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            LocationSeoActionQueueSummary::class,
        ];
    }
}
