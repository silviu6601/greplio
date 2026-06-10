<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages;

use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditAlertNotificationPreference extends EditRecord
{
    protected static string $resource = AlertNotificationPreferenceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (): bool => AlertNotificationPreferenceResource::canDelete($this->record)),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->validateSelectableChannel($data['channel']);
        $user = $this->resolvePreferenceUser($data);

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

    private function validateSelectableChannel(string $channel): void
    {
        if (! AlertNotificationPreferenceResource::canSelectChannel($channel)) {
            throw ValidationException::withMessages([
                'channel' => __('This notification channel is not enabled for this workspace.'),
            ]);
        }
    }

    private function resolvePreferenceUser(array $data): ?User
    {
        if (! AlertNotificationPreferenceResource::canManageTeamPreferences()) {
            return auth()->user();
        }

        if (! isset($data['user_id']) || $data['user_id'] === null) {
            return null;
        }

        $user = User::query()->findOrFail($data['user_id']);

        if ($user->is_blocked || ! $user->canAccessTenant(Filament::getTenant())) {
            throw ValidationException::withMessages([
                'user_id' => __('The selected user cannot be edited for this workspace.'),
            ]);
        }

        return $user;
    }
}
