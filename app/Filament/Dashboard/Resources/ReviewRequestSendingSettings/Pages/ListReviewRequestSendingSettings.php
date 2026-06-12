<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;

class ListReviewRequestSendingSettings extends ListRecords
{
    protected static string $resource = ReviewRequestSendingSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn (): bool => static::getModel()::query()->where('tenant_id', Filament::getTenant()->id)->doesntExist()),
        ];
    }

    public function getSubheading(): ?string
    {
        return __('Configure email or SMS senders only when you are ready to send compliant review requests.');
    }
}
