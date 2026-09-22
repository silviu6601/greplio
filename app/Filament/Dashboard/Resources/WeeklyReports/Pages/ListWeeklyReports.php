<?php

namespace App\Filament\Dashboard\Resources\WeeklyReports\Pages;

use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\Location;
use App\Services\Greplio\ReputationReportService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Support\Htmlable;

class ListWeeklyReports extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'hq_reports';

    protected static string $resource = WeeklyReportResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Report History');
    }

    public function getHeading(): string|Htmlable
    {
        return __('Report History');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Weekly, monthly and manually generated reports for this workspace.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateReport')
                ->label(__('Generate report'))
                ->visible(fn (): bool => $this->canManageReports())
                ->schema([
                    Select::make('period_type')
                        ->label(__('Period Type'))
                        ->options(ReportPeriodType::options())
                        ->default(ReportPeriodType::WEEKLY)
                        ->live()
                        ->required(),
                    Select::make('location_scope')
                        ->label(__('Location Scope'))
                        ->options(ReportLocationScope::options())
                        ->default(ReportLocationScope::ALL)
                        ->live()
                        ->required(),
                    Select::make('single_location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => $this->locationOptions())
                        ->searchable()
                        ->visible(fn (Get $get): bool => $get('location_scope') === ReportLocationScope::SINGLE)
                        ->required(fn (Get $get): bool => $get('location_scope') === ReportLocationScope::SINGLE),
                    Select::make('selected_location_ids')
                        ->label(__('Selected Locations'))
                        ->options(fn (): array => $this->locationOptions())
                        ->multiple()
                        ->searchable()
                        ->visible(fn (Get $get): bool => $get('location_scope') === ReportLocationScope::SELECTED)
                        ->required(fn (Get $get): bool => $get('location_scope') === ReportLocationScope::SELECTED),
                    DatePicker::make('period_start')
                        ->label(__('Period Start'))
                        ->default(now()->startOfWeek()->toDateString())
                        ->required(),
                    DatePicker::make('period_end')
                        ->label(__('Period End'))
                        ->default(now()->endOfWeek()->toDateString())
                        ->visible(fn (Get $get): bool => $get('period_type') === ReportPeriodType::CUSTOM)
                        ->required(fn (Get $get): bool => $get('period_type') === ReportPeriodType::CUSTOM),
                ])
                ->action(function (array $data, ReputationReportService $reportService): void {
                    $locationIds = $this->locationIdsFromActionData($data);
                    $periodStart = Carbon::parse($data['period_start']);

                    match ($data['period_type']) {
                        ReportPeriodType::DAILY => $reportService->generateDailyReport(Filament::getTenant(), $periodStart, $locationIds),
                        ReportPeriodType::MONTHLY => $reportService->generateMonthlyReport(Filament::getTenant(), $periodStart, $locationIds),
                        ReportPeriodType::CUSTOM => $reportService->generateCustomReport(
                            Filament::getTenant(),
                            $periodStart,
                            Carbon::parse($data['period_end']),
                            $locationIds,
                        ),
                        default => $reportService->generateWeeklyReport(Filament::getTenant(), $periodStart, $locationIds),
                    };

                    Notification::make()
                        ->success()
                        ->title(__('HQ report generated'))
                        ->send();
                }),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function locationOptions(): array
    {
        return Location::query()
            ->where('tenant_id', Filament::getTenant()->id)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->toArray();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, int|string>
     */
    private function locationIdsFromActionData(array $data): array
    {
        return match ($data['location_scope']) {
            ReportLocationScope::SINGLE => [$data['single_location_id']],
            ReportLocationScope::SELECTED => $data['selected_location_ids'] ?? [],
            default => [],
        };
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
