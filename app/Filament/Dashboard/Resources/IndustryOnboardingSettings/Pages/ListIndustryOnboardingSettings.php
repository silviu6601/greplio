<?php

namespace App\Filament\Dashboard\Resources\IndustryOnboardingSettings\Pages;

use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIndustryOnboardingSettings extends ListRecords
{
    protected static string $resource = IndustryOnboardingSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
