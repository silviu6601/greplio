<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditAlertNotificationPreference extends EditRecord
{
    protected static string $resource = AlertNotificationPreferenceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $user = isset($data['user_id']) && $data['user_id'] !== null
            ? User::query()->findOrFail($data['user_id'])
            : null;

        return app(AlertNotificationPreferenceService::class)->updatePreference(
            Filament::getTenant(),
            $user,
            $data['channel'],
            $data['alert_type'],
            (bool) ($data['enabled'] ?? false),
            $data['destination'] ?? null,
            $data['metadata'] ?? null,
        );
    }
}
