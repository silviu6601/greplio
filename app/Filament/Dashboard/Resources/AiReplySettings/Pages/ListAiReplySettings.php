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
        return __('Control when Greplio creates AI reply drafts. Drafts are never auto-posted.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
