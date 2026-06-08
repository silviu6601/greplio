<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestRecipients\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReviewRequestRecipients extends ListRecords
{
    protected static string $resource = ReviewRequestRecipientResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
