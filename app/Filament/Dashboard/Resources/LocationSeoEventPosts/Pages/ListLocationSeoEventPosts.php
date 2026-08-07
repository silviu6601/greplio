<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPosts\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventPosts\LocationSeoEventPostResource;
use App\Filament\Dashboard\Resources\LocationSeoEventPosts\Widgets\EventPostSummary;
use Filament\Resources\Pages\ListRecords;

class ListLocationSeoEventPosts extends ListRecords
{
    protected static string $resource = LocationSeoEventPostResource::class;

    public function getTitle(): string
    {
        return __('Location SEO Event Posts');
    }

    public function getSubheading(): ?string
    {
        return __('Review local event-inspired Google post drafts. Greplio never publishes automatically.');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            EventPostSummary::class,
        ];
    }
}
