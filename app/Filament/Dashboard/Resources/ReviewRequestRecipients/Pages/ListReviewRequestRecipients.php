<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestRecipients\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReviewRequestRecipients extends ListRecords
{
    protected static string $resource = ReviewRequestRecipientResource::class;

    public function getSubheading(): ?string
    {
        return __('Manage eligible customers who can receive honest feedback requests.');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
