<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Services\Greplio\IndustryOnboardingPackService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateBrandVoiceSetting extends CreateRecord
{
    protected static string $resource = BrandVoiceSettingResource::class;

    private ?string $industry = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;
        $this->industry = $data['industry'] ?? null;
        unset($data['industry']);

        return $data;
    }

    protected function afterCreate(): void
    {
        if ($this->industry === null) {
            return;
        }

        app(IndustryOnboardingPackService::class)->applyDefaultsToTenant(
            Filament::getTenant(),
            $this->industry,
            [
                'apply_brand_voice' => false,
                'metadata' => [
                    'source' => 'manually_selected',
                ],
            ],
        );
    }
}
