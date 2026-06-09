<?php

namespace App\Filament\Dashboard\Resources\ReputationTasks\Pages;

use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\ReputationTaskService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateReputationTask extends CreateRecord
{
    protected static string $resource = ReputationTaskResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $location = LocationScopedDashboardResource::locations()->findOrFail($data['location_id']);

        return app(ReputationTaskService::class)->createForLocation(Filament::getTenant(), $location, $data, auth()->user());
    }
}
