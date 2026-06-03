<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use Filament\Resources\Pages\ListRecords;

class ListReviewRiskAlerts extends ListRecords
{
    protected static string $resource = ReviewRiskAlertResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
