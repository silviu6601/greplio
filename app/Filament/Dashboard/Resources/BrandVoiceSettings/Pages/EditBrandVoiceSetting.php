<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Services\Greplio\IndustryOnboardingPackService;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;

class EditBrandVoiceSetting extends EditRecord
{
    protected static string $resource = BrandVoiceSettingResource::class;

    private ?string $industry = null;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->visible(false),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['industry'] = BrandVoiceSettingResource::industryForCurrentTenant();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->industry = $data['industry'] ?? null;
        unset($data['industry']);

        return $data;
    }

    protected function afterSave(): void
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
