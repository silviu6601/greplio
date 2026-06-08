<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestRecipients\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestRecipient extends CreateRecord
{
    protected static string $resource = ReviewRequestRecipientResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return static::getModel()::query()->create([
            ...$data,
            'tenant_id' => Filament::getTenant()->id,
        ]);
    }
}
