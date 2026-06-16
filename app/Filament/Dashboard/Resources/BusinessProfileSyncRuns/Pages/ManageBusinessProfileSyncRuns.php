<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\Pages;

use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use Filament\Resources\Pages\ManageRecords;

class ManageBusinessProfileSyncRuns extends ManageRecords
{
    protected static string $resource = BusinessProfileSyncRunResource::class;

    public function getSubheading(): ?string
    {
        return __('Sync history shows recent Google profile import activity.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
