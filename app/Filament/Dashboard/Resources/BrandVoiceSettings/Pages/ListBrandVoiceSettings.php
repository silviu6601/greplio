<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListBrandVoiceSettings extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'brand_voice';

    protected static string $resource = BrandVoiceSettingResource::class;

    public function getTitle(): string
    {
        return __('Brand Voice');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Tell Greplio what kind of business this is, how replies should sound, and when AI draft replies are allowed.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
            CreateAction::make()
                ->label(__('New Brand Voice')),
        ];
    }
}
