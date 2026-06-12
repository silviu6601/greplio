<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\Pages;

use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use Filament\Resources\Pages\ManageRecords;

class ManageBusinessProfileSyncRuns extends ManageRecords
{
    protected static string $resource = BusinessProfileSyncRunResource::class;

    public function getSubheading(): ?string
    {
        return __('Track business profile import and sync activity.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
