<?php

namespace App\Filament\Dashboard\Resources\CustomerDataConnections\Pages;

use App\Constants\CustomerDataConnectionStatus;
use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditCustomerDataConnection extends EditRecord
{
    protected static string $resource = CustomerDataConnectionResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['external_location_mapping'] = collect($data['external_location_mapping'] ?? [])
            ->map(fn (mixed $value, mixed $key): array => is_array($value)
                ? $value
                : ['external_key' => (string) $key, 'location_id' => (int) $value])
            ->values()
            ->all();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $map = [];
        foreach ($data['external_location_mapping'] ?? [] as $row) {
            if (filled($row['external_key'] ?? null) && filled($row['location_id'] ?? null)) {
                $map[(string) $row['external_key']] = (int) $row['location_id'];
            }
        }
        $data['external_location_mapping'] = $map;

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('revoke')
                ->label(__('Revoke credential'))
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->record->status === CustomerDataConnectionStatus::ACTIVE)
                ->action(function (): void {
                    $this->record->update(['status' => CustomerDataConnectionStatus::REVOKED]);
                    Notification::make()->title(__('Credential revoked.'))->danger()->send();
                }),
        ];
    }
}
