<?php

namespace App\Filament\Dashboard\Resources\AiReplySettings\Pages;

use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAiReplySettings extends ListRecords
{
    protected static string $resource = AiReplySettingResource::class;

    public function getSubheading(): ?string
    {
        return __('Configure how Greplio drafts safe, brand-aware review responses.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
