<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Services\Greplio\ReviewRequestCampaignService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestCampaign extends CreateRecord
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(ReviewRequestCampaignService::class)->createCampaign(Filament::getTenant(), auth()->user(), $data);
    }
}
