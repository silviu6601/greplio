<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Services\Greplio\WeeklyReportService;
use App\Services\TenantPermissionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListWeeklyReports extends ListRecords
{
    protected static string $resource = WeeklyReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateWeeklyReport')
                ->label(__('Generate weekly report'))
                ->visible(fn (): bool => $this->canManageReports())
                ->schema([
                    DatePicker::make('period_start')
                        ->label(__('Period Start'))
                        ->default(now()->startOfWeek()->toDateString())
                        ->required(),
                    DatePicker::make('period_end')
                        ->label(__('Period End'))
                        ->default(now()->endOfWeek()->toDateString())
                        ->required(),
                ])
                ->action(function (array $data, WeeklyReportService $weeklyReportService): void {
                    $weeklyReportService->generateForTenant(
                        Filament::getTenant(),
                        $data['period_start'],
                        $data['period_end'],
                    );

                    Notification::make()
                        ->success()
                        ->title(__('Weekly report generated'))
                        ->send();
                }),
        ];
    }

    private function canManageReports(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }
}
