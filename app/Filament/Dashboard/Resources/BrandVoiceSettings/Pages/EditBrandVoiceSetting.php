<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBrandVoiceSetting extends EditRecord
{
    protected static string $resource = BrandVoiceSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->visible(false),
        ];
    }
}
