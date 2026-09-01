<?php

namespace App\Filament\Dashboard\Resources\CustomerDataConnections\Pages;

use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use App\Models\CustomerDataConnection;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateCustomerDataConnection extends CreateRecord
{
    protected static string $resource = CustomerDataConnectionResource::class;

    private string $generatedToken = '';

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->generatedToken = CustomerDataConnection::generateToken();

        $data['token_hash'] = CustomerDataConnection::hashToken($this->generatedToken);
        $data['token_preview'] = CustomerDataConnection::tokenPreview($this->generatedToken);
        $data['tenant_id'] = filament()->getTenant()?->id;
        $data['created_by_user_id'] = auth()->id();

        return $data;
    }

    protected function afterCreate(): void
    {
        session()->flash('customer_data_created_token', $this->generatedToken);

        Notification::make()
            ->title(__('Integration token created'))
            ->body(__('Copy the token now — it will not be shown again.'))
            ->info()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
