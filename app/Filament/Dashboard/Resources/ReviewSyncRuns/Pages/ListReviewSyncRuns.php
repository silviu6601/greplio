<?php

namespace App\Filament\Dashboard\Resources\ReviewSyncRuns\Pages;

use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use Filament\Resources\Pages\ListRecords;

class ListReviewSyncRuns extends ListRecords
{
    protected static string $resource = ReviewSyncRunResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
