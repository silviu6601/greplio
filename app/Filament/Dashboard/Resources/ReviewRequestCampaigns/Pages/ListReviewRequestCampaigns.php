<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Models\ReviewRequestCampaign;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;

class ListReviewRequestCampaigns extends ListRecords
{
    protected static string $resource = ReviewRequestCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [];
    }

    public function getSubheading(): ?string
    {
        $lastSent = ReviewRequestCampaign::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->whereNotNull('last_sent_at')
            ->latest('last_sent_at')
            ->first();

        return $lastSent === null ? null : __('Last sent campaign: :name at :time', [
            'name' => $lastSent->name,
            'time' => $lastSent->last_sent_at?->toDayDateTimeString(),
        ]);
    }
}
