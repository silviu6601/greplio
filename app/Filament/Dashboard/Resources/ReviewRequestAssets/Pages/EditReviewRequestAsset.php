<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Models\Location;
use App\Services\Greplio\ReviewRequestAssetService;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditReviewRequestAsset extends EditRecord
{
    protected static string $resource = ReviewRequestAssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        Location::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->findOrFail($data['location_id']);

        return app(ReviewRequestAssetService::class)->updateAsset(Filament::getTenant(), $record, $data);
    }
}
