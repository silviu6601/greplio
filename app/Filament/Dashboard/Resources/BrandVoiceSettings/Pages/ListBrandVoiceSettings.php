<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBrandVoiceSettings extends ListRecords
{
    protected static string $resource = BrandVoiceSettingResource::class;

    public function getTitle(): string
    {
        return __('Brand Voice');
    }

    public function getSubheading(): ?string
    {
        return __('Tell Greplio what kind of business this is, how replies should sound, and when AI draft replies are allowed.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('New Brand Voice')),
        ];
    }
}
