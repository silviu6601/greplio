<?php

namespace App\Filament\Dashboard\Resources\IndustryOnboardingSettings\Pages;

use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Services\Greplio\IndustryOnboardingPackService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateIndustryOnboardingSetting extends CreateRecord
{
    protected static string $resource = IndustryOnboardingSettingResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(IndustryOnboardingPackService::class)->applyDefaultsToTenant(
            Filament::getTenant(),
            $data['industry'],
            [
                'apply_brand_voice' => (bool) ($data['apply_brand_voice_defaults'] ?? true),
                'overwrite_brand_voice' => (bool) ($data['overwrite_brand_voice'] ?? false),
            ],
        );
    }
}
