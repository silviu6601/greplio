<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Pages;

use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use Filament\Resources\Pages\ViewRecord;

class ViewWeeklyReport extends ViewRecord
{
    protected static string $resource = WeeklyReportResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
