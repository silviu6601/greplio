<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBrandVoiceSettings extends ListRecords
{
    protected static string $resource = BrandVoiceSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
