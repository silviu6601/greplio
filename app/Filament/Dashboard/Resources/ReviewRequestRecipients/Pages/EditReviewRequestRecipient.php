<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestRecipients\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditReviewRequestRecipient extends EditRecord
{
    protected static string $resource = ReviewRequestRecipientResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
