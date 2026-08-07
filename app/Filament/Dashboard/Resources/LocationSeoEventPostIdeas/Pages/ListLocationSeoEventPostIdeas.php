<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPostIdeas\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventPostIdeas\LocationSeoEventPostIdeaResource;
use App\Models\LocationSeoEventPostIdea;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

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

    protected function getTableQuery(): Builder
    {
        return LocationSeoEventPostIdea::query()->whereRaw('1 = 0');
    }

    protected function getHeaderWidgets(): array
    {
        return [];
    }
}
