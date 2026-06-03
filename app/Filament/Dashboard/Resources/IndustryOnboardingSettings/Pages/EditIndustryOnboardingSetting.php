<?php

namespace App\Filament\Dashboard\Resources\IndustryOnboardingSettings\Pages;

use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Services\Greplio\IndustryOnboardingPackService;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditIndustryOnboardingSetting extends EditRecord
{
    protected static string $resource = IndustryOnboardingSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->visible(false),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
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
