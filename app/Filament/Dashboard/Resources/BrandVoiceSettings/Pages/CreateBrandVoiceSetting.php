<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateBrandVoiceSetting extends CreateRecord
{
    protected static string $resource = BrandVoiceSettingResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }
}
