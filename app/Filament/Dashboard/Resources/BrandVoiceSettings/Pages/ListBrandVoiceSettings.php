<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBrandVoiceSettings extends ListRecords
{
    protected static string $resource = BrandVoiceSettingResource::class;

    public function getSubheading(): ?string
    {
        return __('Tell Greplio what kind of business this is and how review replies should sound.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
