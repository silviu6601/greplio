<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\ReportPeriodType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\WeeklyReport;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSuccessLoopService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GrowthAndIssuesSummaryService;
use App\Services\Greplio\ReputationReportService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Step 24H.3 — one customer-facing Reports destination.
 *
 * Composes the existing canonical report artifacts and services. No new
 * report engine, no regeneration on render, no provider or AI calls.
 */
class Reports extends Page implements HasActions
{
    use HasPageHelp;
    use InteractsWithActions;

    protected string $pageHelpKey = 'reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.dashboard.pages.reports';

    public static function getNavigationLabel(): string
    {
        return __('Reports');
    }

    public function getTitle(): string
    {
        return __('Reports');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('What happened, what Greplio prepared, and what changed over time.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateReport')
                ->label(__('Generate report'))
                ->icon(Heroicon::OutlinedSparkles)
                ->visible(fn (): bool => self::canManageReports())
                ->modalHeading(__('Generate a report now'))
                ->modalSubmitActionLabel(__('Generate'))
                ->schema([
                    Select::make('period_type')
                        ->label(__('Report type'))
                        ->options(self::reportTypeOptions())
                        ->default(ReportPeriodType::WEEKLY)
                        ->live()
                        ->required(),
                    Select::make('location_scope')
                        ->label(__('Scope'))
                        ->options([
                            'all' => __('All locations'),
                            'single' => __('One location'),
                        ])
                        ->default('all')
                        ->live()
                        ->required(),
                    Select::make('single_location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => self::locationOptions())
                        ->searchable()
                        ->visible(fn (Get $get): bool => $get('location_scope') === 'single')
                        ->required(fn (Get $get): bool => $get('location_scope') === 'single'),
                    DatePicker::make('period_start')
                        ->label(__('Period start'))
                        ->default(now()->startOfWeek()->toDateString())
                        ->required(),
                    DatePicker::make('period_end')
                        ->label(__('Period end'))
                        ->default(now()->endOfWeek()->toDateString())
                        ->visible(fn (Get $get): bool => $get('period_type') === ReportPeriodType::CUSTOM)
                        ->required(fn (Get $get): bool => $get('period_type') === ReportPeriodType::CUSTOM),
                ])
                ->action(function (array $data, ReputationReportService $reportService): void {
                    $tenant = Filament::getTenant();

                    if ($tenant === null) {
                        return;
                    }

                    $locationIds = $data['location_scope'] === 'single'
                        ? [(int) $data['single_location_id']]
                        : self::accessibleLocationIds();

                    $periodStart = Carbon::parse($data['period_start']);

                    match ($data['period_type']) {
                        ReportPeriodType::DAILY => $reportService->generateDailyReport($tenant, $periodStart, $locationIds),
                        ReportPeriodType::MONTHLY => $reportService->generateMonthlyReport($tenant, $periodStart, $locationIds),
                        ReportPeriodType::CUSTOM => $reportService->generateCustomReport($tenant, $periodStart, Carbon::parse($data['period_end']), $locationIds),
                        default => $reportService->generateWeeklyReport($tenant, $periodStart, $locationIds),
                    };

                    Notification::make()
                        ->success()
                        ->title(__('Report generated'))
                        ->send();
                }),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function reportTypeOptions(): array
    {
        return [
            ReportPeriodType::DAILY => __('Daily'),
            ReportPeriodType::WEEKLY => __('Weekly'),
            ReportPeriodType::MONTHLY => __('Monthly'),
            ReportPeriodType::CUSTOM => __('Custom range'),
        ];
    }

    /**
     * Customer-facing label for any persisted period type.
     */
    public static function reportTypeLabel(string $periodType): string
    {
        return match ($periodType) {
            ReportPeriodType::DAILY => __('Daily'),
            ReportPeriodType::WEEKLY,
            ReportPeriodType::CUSTOMER_WEEKLY => __('Weekly'),
            ReportPeriodType::MONTHLY,
            ReportPeriodType::MONTHLY_VALUE_REVIEW,
            ReportPeriodType::FIRST_MONTH => __('Monthly'),
            ReportPeriodType::CUSTOM => __('Custom range'),
            default => __(str($periodType)->headline()->toString()),
        };
    }

    public function latestReport(): ?WeeklyReport
    {
        return $this->historyQuery()->first();
    }

    /**
     * @return Collection<int, WeeklyReport>
     */
    public function history(): Collection
    {
        return $this->historyQuery()->limit(20)->get();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function outcomes(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! self::canViewReports()) {
            return null;
        }

        return app(GrowthAndIssuesSummaryService::class)->summaryFor($tenant, $user);
    }

    /**
     * Multi-location only. Never shows empty HQ concepts to single-location
     * customers, and never fabricates comparisons.
     *
     * @return array<string, mixed>|null
     */
    public function hqIntelligence(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! self::canViewReports()) {
            return null;
        }

        if (count(self::accessibleLocationIds()) < 2) {
            return null;
        }

        return app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $user);
    }

    /**
     * Latest weekly customer brief summary, reusing the canonical loop service.
     *
     * @return array<string, mixed>|null
     */
    public function brief(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! self::canViewReports()) {
            return null;
        }

        return app(GreplioCustomerSuccessLoopService::class)->stateFor($tenant, $user);
    }

    public static function canViewReports(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function canManageReports(): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public static function canAccess(): bool
    {
        return self::canViewReports();
    }

    /**
     * @return array<int, int>
     */
    private static function accessibleLocationIds(): array
    {
        return LocationScopedDashboardResource::locationIds()
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function locationOptions(): array
    {
        return LocationScopedDashboardResource::locationOptions();
    }

    /**
     * @return Builder<WeeklyReport>
     */
    private function historyQuery()
    {
        $tenant = Filament::getTenant();

        return WeeklyReport::query()
            ->where('tenant_id', $tenant?->getKey())
            ->orderByDesc('generated_at')
            ->orderByDesc('id');
    }
}
