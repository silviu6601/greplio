<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestCampaign extends CreateRecord
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reviewSendingSettings')
                ->label(__('Review Sending Settings'))
                ->icon('heroicon-o-cog-6-tooth')
                ->url(fn (): string => $this->settingsUrl()),
        ];
    }

    protected function handleRecordCreation(array $data): Model
    {
        return app(ReviewRequestCampaignService::class)->createCampaign(Filament::getTenant(), auth()->user(), $data);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->record]);
    }

    private function settingsUrl(): string
    {
        $setting = ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->first();

        if ($setting === null) {
            return ReviewRequestSendingSettingResource::getUrl('create');
        }

        return ReviewRequestSendingSettingResource::getUrl('edit', ['record' => $setting]);
    }
}
