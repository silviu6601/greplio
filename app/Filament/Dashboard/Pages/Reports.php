<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\ReportPeriodType;
use App\Constants\ReportScheduleCadence;
use App\Constants\ReportScopeType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\LocationGroup;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleRecipient;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSuccessLoopService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GrowthAndIssuesSummaryService;
use App\Services\Greplio\Reports\ReportScheduleService;
use App\Services\Greplio\Reports\ReportViewService;
use App\Services\Greplio\ReputationReportService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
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

    public ?int $editingScheduleId = null;

    /**
     * Step 33B — compact period controls live on the page, not in a giant card.
     */
    public string $periodType = 'weekly';

    /** 'all' or a location id as string, so the compact select binds safely. */
    public string $locationScope = 'all';

    public static function periodTypeOptions(): array
    {
        return [
            'weekly' => __('Weekly'),
            'monthly' => __('Monthly'),
        ];
    }

    public function updatedPeriodType(): void
    {
        $this->dispatch('$refresh');
    }

    public function updatedLocationScope(): void
    {
        $this->dispatch('$refresh');
    }

    /**
     * Step 33B — the one current reporting period, from the Step 33A contract.
     *
     * @return array<string, mixed>
     */
    public function currentPeriodReport(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || ! self::canViewReports()) {
            return [];
        }

        return app(ReportViewService::class)->forPeriod(
            $tenant,
            in_array($this->periodType, ['weekly', 'monthly'], true) ? $this->periodType : 'weekly',
            $this->locationScope === 'all' || $this->locationScope === '' ? [] : [(int) $this->locationScope],
        );
    }

    /**
     * Step 33B — permission-safe CTA targets for attention items.
     */
    public static function attentionUrl(string $target): string
    {
        return match ($target) {
            'reviews' => ReviewResource::canAccess()
                ? ReviewResource::getUrl(tenant: Filament::getTenant())
                : static::getUrl(tenant: Filament::getTenant()),
            'customer_issues' => CustomerIssueResource::canAccess()
                ? CustomerIssueResource::getUrl(tenant: Filament::getTenant())
                : static::getUrl(tenant: Filament::getTenant()),
            'review_requests' => ReviewRequestCampaignResource::canAccess()
                ? ReviewRequestCampaignResource::getUrl(tenant: Filament::getTenant())
                : static::getUrl(tenant: Filament::getTenant()),
            default => static::getUrl(tenant: Filament::getTenant()),
        };
    }

    /**
     * Step 33B.1 — the sidebar shows Reports > Overview; the group is the parent.
     */
    public static function getNavigationLabel(): string
    {
        return __('Overview');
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
            Action::make('viewAllReports')
                ->label(__('Report history'))
                ->icon(Heroicon::OutlinedRectangleStack)
                ->color('gray')
                ->visible(fn (): bool => self::canViewReports())
                ->url(fn (): string => WeeklyReportResource::getUrl(tenant: Filament::getTenant())),
            Action::make('automaticReport')
                ->label(fn (): string => $this->editingScheduleId === null ? __('Add automatic report') : __('Edit automatic report'))
                ->icon(Heroicon::OutlinedClock)
                ->color('gray')
                ->visible(fn (): bool => self::canManageReports())
                ->modalHeading(fn (): string => $this->editingScheduleId === null ? __('Add automatic report') : __('Edit automatic report'))
                /*
                 * Step 33A — this is a PAGE-level header action, so it has no
                 * schema component to resolve the `Get` utility from; asking for
                 * `Get` here threw "Call to a member function makeGetUtility()
                 * on null" whenever the modal was opened. The action's own form
                 * data is the correct, component-independent source.
                 */
                ->modalDescription(fn (array $data): string => $this->automaticReportSummary(
                    $data['cadence'] ?? null,
                    $data['scope_type'] ?? null,
                    $data['send_time'] ?? null,
                    isset($data['day_of_week']) ? (int) $data['day_of_week'] : null,
                    isset($data['day_of_month']) ? (int) $data['day_of_month'] : null,
                    (array) ($data['weekdays'] ?? []),
                ))
                ->modalSubmitActionLabel(__('Save'))
                ->fillForm(fn (): array => $this->automaticReportFormData())
                ->schema([
                    Select::make('cadence')
                        ->label(__('How often?'))
                        ->options(ReportScheduleCadence::options())
                        ->default(ReportScheduleCadence::WEEKLY)
                        ->live()
                        ->required(),
                    CheckboxList::make('weekdays')
                        ->label(__('Which days?'))
                        ->options(self::weekdayOptions())
                        ->columns(4)
                        ->visible(fn (Get $get): bool => $get('cadence') === ReportScheduleCadence::CUSTOM)
                        ->required(fn (Get $get): bool => $get('cadence') === ReportScheduleCadence::CUSTOM),
                    Select::make('day_of_week')
                        ->label(__('Which day?'))
                        ->options(self::weekdayOptions())
                        ->default(1)
                        ->visible(fn (Get $get): bool => $get('cadence') === ReportScheduleCadence::WEEKLY)
                        ->required(fn (Get $get): bool => $get('cadence') === ReportScheduleCadence::WEEKLY),
                    Select::make('day_of_month')
                        ->label(__('Which day of the month?'))
                        ->options(collect(range(1, 28))->mapWithKeys(fn (int $day): array => [$day => (string) $day])->all())
                        ->default(1)
                        ->visible(fn (Get $get): bool => $get('cadence') === ReportScheduleCadence::MONTHLY)
                        ->required(fn (Get $get): bool => $get('cadence') === ReportScheduleCadence::MONTHLY),
                    TimePicker::make('send_time')
                        ->label(__('What time?'))
                        ->seconds(false)
                        ->format('H:i')
                        ->default('08:00')
                        ->required(),
                    Select::make('scope_type')
                        ->label(__('Which locations?'))
                        ->options(fn (): array => $this->scopeOptions())
                        ->default(ReportScopeType::ALL)
                        ->live()
                        ->required(),
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => self::locationOptions())
                        ->searchable()
                        ->visible(fn (Get $get): bool => $get('scope_type') === ReportScopeType::LOCATION)
                        ->required(fn (Get $get): bool => $get('scope_type') === ReportScopeType::LOCATION),
                    Select::make('location_group_id')
                        ->label(__('Location group'))
                        ->options(fn (): array => $this->locationGroupOptions())
                        ->searchable()
                        ->visible(fn (Get $get): bool => $get('scope_type') === ReportScopeType::GROUP)
                        ->required(fn (Get $get): bool => $get('scope_type') === ReportScopeType::GROUP),
                    Toggle::make('include_responsible_people')
                        ->label(__('Include the people responsible for these locations'))
                        ->helperText(__('They receive reports when their location access has “Receives reports” enabled.'))
                        ->default(true),
                    Select::make('member_ids')
                        ->label(__('Additional team members'))
                        ->options(fn (): array => self::memberOptions())
                        ->multiple()
                        ->searchable(),
                    TextInput::make('external_email')
                        ->label(__('Add an email address'))
                        ->email()
                        ->helperText(__('Report delivery only — this never creates a user, member or access.'))
                        ->dehydrated(false),
                ])
                ->action(function (array $data): void {
                    $tenant = Filament::getTenant();
                    $user = auth()->user();

                    if ($tenant === null) {
                        return;
                    }

                    $service = app(ReportScheduleService::class);
                    $payload = $this->automaticReportPayload($data);

                    if ($this->editingScheduleId !== null) {
                        $schedule = ReportSchedule::query()
                            ->where('tenant_id', $tenant->getKey())
                            ->whereKey($this->editingScheduleId)
                            ->first();

                        if ($schedule !== null) {
                            $service->update($schedule, $payload);
                        }
                    } else {
                        $service->create($tenant, $user, $payload);
                    }

                    $this->editingScheduleId = null;
                    $this->unmountAction();

                    Notification::make()
                        ->title(__('Automatic report saved.'))
                        ->success()
                        ->send();
                }),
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
     * Step 33B — canonical-first "Previous reports" rows for the main page.
     *
     * @return array<int, array<string, mixed>>
     */
    public function previousReports(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || ! self::canViewReports()) {
            return [];
        }

        return app(ReportViewService::class)->historyRows($tenant, limit: 5, canonicalOnly: true);
    }

    /**
     * Step 33B — compact delivery settings summary.
     *
     * @return array<string, mixed>
     */
    public function deliverySummary(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || ! self::canViewReports()) {
            return ['weekly' => '', 'monthly' => '', 'recipients' => '', 'schedules' => 0];
        }

        return app(ReportViewService::class)->deliverySummary($tenant);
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

    public function automaticReports(): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || ! self::canViewReports()) {
            return collect();
        }

        $service = app(ReportScheduleService::class);

        return $service->forTenant($tenant)->map(function (ReportSchedule $schedule) use ($service): array {
            return [
                'id' => (int) $schedule->id,
                'enabled' => (bool) $schedule->is_enabled,
                'report' => self::reportTypeLabel(ReportScheduleCadence::reportPeriodType((string) $schedule->cadence)),
                'scope' => $this->scopeLabel($schedule),
                'when' => $service->describe($schedule),
                'recipients' => $schedule->recipients->count() + ($schedule->include_responsible_people ? 1 : 0),
                'next' => $service->nextDueAt($schedule)?->isoFormat('ddd, D MMM YYYY HH:mm'),
            ];
        });
    }

    public function startEdit(int $scheduleId): void
    {
        if ($this->ownedSchedule($scheduleId) === null) {
            return;
        }

        $this->editingScheduleId = $scheduleId;
        $this->mountAction('automaticReport');
    }

    public function toggleSchedule(int $scheduleId): void
    {
        $schedule = $this->ownedSchedule($scheduleId);

        if ($schedule === null) {
            return;
        }

        app(ReportScheduleService::class)->setEnabled($schedule, ! $schedule->is_enabled);

        Notification::make()
            ->title($schedule->is_enabled ? __('Automatic report enabled.') : __('Automatic report disabled.'))
            ->success()
            ->send();
    }

    public function deleteSchedule(int $scheduleId): void
    {
        $schedule = $this->ownedSchedule($scheduleId);

        if ($schedule === null) {
            return;
        }

        app(ReportScheduleService::class)->delete($schedule);

        Notification::make()
            ->title(__('Automatic report deleted.'))
            ->success()
            ->send();
    }

    private function ownedSchedule(int $scheduleId): ?ReportSchedule
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || ! self::canManageReports()) {
            return null;
        }

        return ReportSchedule::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereKey($scheduleId)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function automaticReportFormData(): array
    {
        $schedule = $this->editingScheduleId === null ? null : $this->ownedSchedule($this->editingScheduleId);

        if ($schedule === null) {
            return [
                'cadence' => ReportScheduleCadence::WEEKLY,
                'day_of_week' => 1,
                'send_time' => '08:00',
                'scope_type' => ReportScopeType::ALL,
                'include_responsible_people' => true,
                'member_ids' => [],
                'external_email' => null,
            ];
        }

        return [
            'cadence' => (string) $schedule->cadence,
            'weekdays' => array_map('intval', (array) $schedule->weekdays),
            'day_of_week' => (int) ($schedule->day_of_week ?: 1),
            'day_of_month' => (int) ($schedule->day_of_month ?: 1),
            'send_time' => (string) $schedule->send_time,
            'scope_type' => (string) $schedule->scope_type,
            'location_id' => $schedule->location_id,
            'location_group_id' => $schedule->location_group_id,
            'include_responsible_people' => (bool) $schedule->include_responsible_people,
            'member_ids' => $schedule->recipients
                ->where('recipient_type', ReportScheduleRecipient::TYPE_USER)
                ->pluck('user_id')
                ->filter()
                ->values()
                ->all(),
            'external_email' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function automaticReportPayload(array $data): array
    {
        $schedule = $this->editingScheduleId === null ? null : $this->ownedSchedule($this->editingScheduleId);

        $emails = $schedule === null
            ? []
            : $schedule->recipients
                ->where('recipient_type', ReportScheduleRecipient::TYPE_EMAIL)
                ->pluck('email')
                ->filter()
                ->all();

        $newEmail = trim((string) ($data['external_email'] ?? ''));

        if ($newEmail !== '') {
            $emails[] = $newEmail;
        }

        return [
            'cadence' => (string) $data['cadence'],
            'weekdays' => $data['weekdays'] ?? null,
            'day_of_week' => $data['day_of_week'] ?? null,
            'day_of_month' => $data['day_of_month'] ?? null,
            'send_time' => (string) ($data['send_time'] ?? '08:00'),
            'timezone' => $this->businessTimezone(),
            'scope_type' => (string) ($data['scope_type'] ?? ReportScopeType::ALL),
            'location_id' => $data['location_id'] ?? null,
            'location_group_id' => $data['location_group_id'] ?? null,
            'include_responsible_people' => (bool) ($data['include_responsible_people'] ?? true),
            'member_ids' => $data['member_ids'] ?? [],
            'external_emails' => $emails,
        ];
    }

    private function automaticReportSummary(
        ?string $cadence,
        ?string $scopeType,
        ?string $sendTime,
        ?int $dayOfWeek,
        ?int $dayOfMonth,
        ?array $weekdays,
    ): string {
        $type = match ($cadence) {
            ReportScheduleCadence::DAILY => __('Daily report'),
            ReportScheduleCadence::MONTHLY => __('Monthly report'),
            default => __('Weekly report'),
        };

        $scope = match ($scopeType) {
            ReportScopeType::LOCATION => __('one location'),
            ReportScopeType::GROUP => __('one location group'),
            default => __('all locations'),
        };

        $time = filled($sendTime) ? (string) $sendTime : '08:00';

        $when = match ($cadence) {
            ReportScheduleCadence::DAILY => __('every day at :time', ['time' => $time]),
            ReportScheduleCadence::MONTHLY => __('on day :day of each month at :time', ['day' => (int) ($dayOfMonth ?: 1), 'time' => $time]),
            ReportScheduleCadence::CUSTOM => __('every :days at :time', [
                'days' => collect((array) $weekdays)
                    ->map(fn ($day): string => self::weekdayOptions()[(int) $day] ?? '')
                    ->filter()
                    ->implode(', '),
                'time' => $time,
            ]),
            default => __('every :day at :time', [
                'day' => self::weekdayOptions()[(int) ($dayOfWeek ?: 1)] ?? __('Monday'),
                'time' => $time,
            ]),
        };

        return $type.' · '.$scope.' · '.$when.' · '.$this->businessTimezone();
    }

    private function scopeLabel(ReportSchedule $schedule): string
    {
        return match ($schedule->scope_type) {
            ReportScopeType::LOCATION => $schedule->location instanceof Location
                ? (string) $schedule->location->name
                : __('Location removed'),
            ReportScopeType::GROUP => $schedule->locationGroup instanceof LocationGroup
                ? (string) $schedule->locationGroup->name
                : __('Group removed'),
            default => __('All locations'),
        };
    }

    /**
     * @return array<int, string>
     */
    public static function weekdayOptions(): array
    {
        return [
            1 => __('Monday'),
            2 => __('Tuesday'),
            3 => __('Wednesday'),
            4 => __('Thursday'),
            5 => __('Friday'),
            6 => __('Saturday'),
            7 => __('Sunday'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function scopeOptions(): array
    {
        $options = [ReportScopeType::ALL => __('All locations')];

        if (count(self::accessibleLocationIds()) > 1) {
            $options[ReportScopeType::LOCATION] = __('One location');
        }

        if ($this->locationGroupOptions() !== []) {
            $options[ReportScopeType::GROUP] = __('A location group');
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    private function locationGroupOptions(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || count(self::accessibleLocationIds()) < 2) {
            return [];
        }

        return LocationGroup::query()
            ->where('tenant_id', $tenant->getKey())
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function memberOptions(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return [];
        }

        return User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->getKey()))
            ->where('is_blocked', false)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private function businessTimezone(): string
    {
        $timezone = LocationScopedDashboardResource::locations()->whereNotNull('timezone')->value('timezone');

        return (string) ($timezone ?: config('app.timezone'));
    }
}
