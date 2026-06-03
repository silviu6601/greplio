<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestAssets\Pages;

use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Models\Location;
use App\Services\Greplio\ReviewRequestAssetService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReviewRequestAsset extends CreateRecord
{
    protected static string $resource = ReviewRequestAssetResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $location = Location::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->findOrFail($data['location_id']);

        return app(ReviewRequestAssetService::class)->createForLocation(Filament::getTenant(), $location, $data);
    }
}
