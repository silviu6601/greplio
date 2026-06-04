<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\Pages;

use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use Filament\Resources\Pages\ManageRecords;

class ManageBusinessProfileSyncRuns extends ManageRecords
{
    protected static string $resource = BusinessProfileSyncRunResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
