<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyApprovals\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyApprovals\ReviewReplyApprovalResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditReviewReplyApproval extends EditRecord
{
    protected static string $resource = ReviewReplyApprovalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
