<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyApprovals\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyApprovals\ReviewReplyApprovalResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReviewReplyApprovals extends ListRecords
{
    protected static string $resource = ReviewReplyApprovalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
