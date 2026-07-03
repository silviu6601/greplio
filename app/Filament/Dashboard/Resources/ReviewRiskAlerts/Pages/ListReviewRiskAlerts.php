<?php

namespace App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages;

use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Widgets\ReviewRiskAlertTriageOverview;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListReviewRiskAlerts extends ListRecords
{
    protected static string $resource = ReviewRiskAlertResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getSubheading(): ?string
    {
        return __('Review customer feedback that may need attention, escalation, or a careful response.');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            ReviewRiskAlertTriageOverview::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
