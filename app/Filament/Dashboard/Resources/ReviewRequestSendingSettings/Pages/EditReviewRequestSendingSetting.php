<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditReviewRequestSendingSetting extends EditRecord
{
    protected static string $resource = ReviewRequestSendingSettingResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $acknowledged = (bool) ($data['compliance_acknowledged'] ?? false);
        unset($data['compliance_acknowledged']);

        if ($acknowledged && $record->compliance_acknowledged_at === null) {
            $data['compliance_acknowledged_at'] = now();
            $data['compliance_acknowledged_by_user_id'] = auth()->id();
        }

        $record->update($data);

        return $record;
    }
}
