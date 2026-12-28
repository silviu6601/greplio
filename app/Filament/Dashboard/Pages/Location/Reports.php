<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Services\MonthlyManager\MonthlyPerformanceReportService;
use App\Services\Prospects\ProspectReportAccessService;

class Reports extends LocationPage
{
    protected static ?string $slug = 'locations/{location}/reports';

    protected string $view = 'filament.dashboard.location.reports';

    public function getTitle(): string
    {
        return __('Reports');
    }

    public function getSubheading(): ?string
    {
        return __('What was done for this business, month by month and week by week.');
    }

    /** @return array<string, mixed> */
    public function month(): array
    {
        return app(MonthlyPerformanceReportService::class)->report($this->location());
    }

    public function hasGrowthReport(): bool
    {
        return app(ProspectReportAccessService::class)->claimed(auth()->user())->isNotEmpty();
    }
}
