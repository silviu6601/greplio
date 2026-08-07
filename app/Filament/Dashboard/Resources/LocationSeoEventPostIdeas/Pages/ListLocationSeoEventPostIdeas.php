<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPostIdeas\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventPostIdeas\LocationSeoEventPostIdeaResource;
use Filament\Resources\Pages\ListRecords;

class ListLocationSeoEventPostIdeas extends ListRecords
{
    protected static string $resource = LocationSeoEventPostIdeaResource::class;

    public function getTitle(): string
    {
        return __('Local Event Post Ideas');
    }

    public function getSubheading(): ?string
    {
        return __('Review Brand Voice-aware Google post drafts inspired by local events. Greplio never publishes automatically.');
    }
}
