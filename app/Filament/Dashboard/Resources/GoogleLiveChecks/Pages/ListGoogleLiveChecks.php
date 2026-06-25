<?php

namespace App\Filament\Dashboard\Resources\GoogleLiveChecks\Pages;

use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use Filament\Resources\Pages\ListRecords;

class ListGoogleLiveChecks extends ListRecords
{
    protected static string $resource = GoogleLiveCheckResource::class;

    public function getSubheading(): ?string
    {
        return __('View recent live Google data checks and troubleshooting history.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
