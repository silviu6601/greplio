<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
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
        LocationScopedDashboardResource::locations()->findOrFail($data['location_id']);

        $data['review_link_source'] = filled($data['review_link_source_label'] ?? null) ? 'auto' : 'manual';

        return app(ReviewRequestAssetService::class)->updateAsset(Filament::getTenant(), $record, $data);
    }
}
