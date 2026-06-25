<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\Pages;

use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use Filament\Resources\Pages\ManageRecords;

class ManageBusinessProfileSyncRuns extends ManageRecords
{
    protected static string $resource = BusinessProfileSyncRunResource::class;

    public function getSubheading(): ?string
    {
        return __('See recent Google profile data imports and whether public profile details changed.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
