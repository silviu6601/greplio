<?php

namespace App\Filament\Dashboard\Resources\AiReplySettings\Pages;

use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAiReplySetting extends EditRecord
{
    protected static string $resource = AiReplySettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
