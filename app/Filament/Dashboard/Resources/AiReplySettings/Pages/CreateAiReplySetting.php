<?php

namespace App\Filament\Dashboard\Resources\AiReplySettings\Pages;

use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateAiReplySetting extends CreateRecord
{
    protected static string $resource = AiReplySettingResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }
}
