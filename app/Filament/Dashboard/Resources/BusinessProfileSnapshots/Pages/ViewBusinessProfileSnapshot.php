<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Pages;

use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use Filament\Resources\Pages\ViewRecord;

class ViewBusinessProfileSnapshot extends ViewRecord
{
    protected static string $resource = BusinessProfileSnapshotResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
