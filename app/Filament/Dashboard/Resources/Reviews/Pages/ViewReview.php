<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use Filament\Resources\Pages\ViewRecord;

class ViewReview extends ViewRecord
{
    protected static string $resource = ReviewResource::class;

    protected function getHeaderActions(): array
    {
        /*
         * Step 25C.1 — no destructive action in the customer review workflow.
         * Deleting an imported Google review is a maintenance operation, so it
         * stays behind the permission-gated row menu on the list page instead
         * of being the most prominent button on the detail page.
         */
        return [
            ReviewResource::editSuggestedReplyAction(),
            ReviewResource::copySuggestedReplyAction(),
            ReviewResource::openOriginalReviewAction(),
        ];
    }
}
