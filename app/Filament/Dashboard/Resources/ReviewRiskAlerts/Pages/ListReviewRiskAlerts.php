<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use Filament\Resources\Pages\ListRecords;

class ListReviewRiskAlerts extends ListRecords
{
    protected static string $resource = ReviewRiskAlertResource::class;

    public function getSubheading(): ?string
    {
        return __('Review customer feedback that may need attention, escalation, or a careful response.');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
