<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use Filament\Resources\Pages\ListRecords;

class ListReviewReplyDrafts extends ListRecords
{
    protected static string $resource = ReviewReplyDraftResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
