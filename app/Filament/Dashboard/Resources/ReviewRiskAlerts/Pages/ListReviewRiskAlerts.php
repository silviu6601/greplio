<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use Filament\Resources\Pages\ListRecords;

class ListReviewRiskAlerts extends ListRecords
{
    protected static string $resource = ReviewRiskAlertResource::class;

    public function getSubheading(): ?string
    {
        return __('Track reviews and issues that may create brand, legal, safety, or compliance risk.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
