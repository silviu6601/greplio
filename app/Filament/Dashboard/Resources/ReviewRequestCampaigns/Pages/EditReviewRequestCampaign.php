<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Constants\ReviewRequestCampaignStatus;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditReviewRequestCampaign extends EditRecord
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->visible(fn (): bool => in_array($this->record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY], true)),
        ];
    }
}
