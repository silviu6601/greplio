<?php

namespace App\Filament\Dashboard\Resources\ReviewSyncRuns\Pages;

use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use Filament\Resources\Pages\ListRecords;

class ListReviewSyncRuns extends ListRecords
{
    protected static string $resource = ReviewSyncRunResource::class;

    public function getSubheading(): ?string
    {
        return __('Check whether review import jobs are running, complete, waiting, or failed.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
