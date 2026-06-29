<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Review;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ViewRecord;

class ViewReview extends ViewRecord
{
    protected static string $resource = ReviewResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ReviewResource::editSuggestedReplyAction(),
            ReviewResource::copySuggestedReplyAction(),
            ReviewResource::openOriginalReviewAction(),
            DeleteAction::make()
                ->tooltip(__('Delete this imported review record from Greplio.'))
                ->visible(fn (Review $record): bool => ReviewResource::canDelete($record)),
        ];
    }
}
