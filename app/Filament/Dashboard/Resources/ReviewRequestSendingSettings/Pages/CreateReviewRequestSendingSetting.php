<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestSendingSetting extends CreateRecord
{
    protected static string $resource = ReviewRequestSendingSettingResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $acknowledged = (bool) ($data['compliance_acknowledged'] ?? false);
        unset($data['compliance_acknowledged']);

        return static::getModel()::query()->create([
            ...$data,
            'tenant_id' => Filament::getTenant()->id,
            'compliance_acknowledged_at' => $acknowledged ? now() : null,
            'compliance_acknowledged_by_user_id' => $acknowledged ? auth()->id() : null,
        ]);
    }
}
