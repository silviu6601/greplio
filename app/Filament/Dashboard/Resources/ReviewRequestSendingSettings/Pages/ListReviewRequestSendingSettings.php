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
        return __('Email and SMS sending are disabled until settings are configured and compliance is acknowledged.');
    }
}
