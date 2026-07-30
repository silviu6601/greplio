<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\ReviewRequestAssetService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestAsset extends CreateRecord
{
    protected static string $resource = ReviewRequestAssetResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $location = LocationScopedDashboardResource::locations()->findOrFail($data['location_id']);

        $data['review_link_source'] = filled($data['review_link_source_label'] ?? null) ? 'auto' : 'manual';

        return app(ReviewRequestAssetService::class)->createForLocation(Filament::getTenant(), $location, $data);
    }
}
