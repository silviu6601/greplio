<?php

namespace App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages;

use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateLocationGrowthPlan extends CreateRecord
{
    protected static string $resource = LocationGrowthPlanResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }
}
