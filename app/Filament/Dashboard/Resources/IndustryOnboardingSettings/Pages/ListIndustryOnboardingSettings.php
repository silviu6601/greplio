<?php

namespace App\Filament\Dashboard\Resources\IndustryOnboardingSettings\Pages;

use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIndustryOnboardingSettings extends ListRecords
{
    protected static string $resource = IndustryOnboardingSettingResource::class;

    public function getSubheading(): ?string
    {
        return __('Choose your business type so templates, risks, tasks, and wording fit your industry.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
