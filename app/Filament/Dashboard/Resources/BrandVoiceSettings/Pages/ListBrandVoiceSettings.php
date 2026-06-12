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
        return __('Set the tone, approved phrases, and words Greplio should avoid in reply drafts.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
