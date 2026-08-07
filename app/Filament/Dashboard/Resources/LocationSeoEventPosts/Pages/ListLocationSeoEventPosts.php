<?php

namespace App\Filament\Dashboard\Resources\LocationSeoEventPosts\Pages;

use App\Filament\Dashboard\Resources\LocationSeoEventPosts\LocationSeoEventPostResource;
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
        return __('Review SEO post drafts inspired by local events. Greplio never publishes automatically.');
    }
}
