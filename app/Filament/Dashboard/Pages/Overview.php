<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\Greplio\Onboarding\GreplioOnboardingChecklistService;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class Overview extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Reputation Overview';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.dashboard.pages.overview';

    public string $period = 'monthly';

    public ?string $date_from = null;

    public ?string $date_until = null;

    public ?int $location_id = null;

    public function mount(): void
    {
        $this->date_from ??= now()->startOfMonth()->toDateString();
        $this->date_until ??= now()->endOfMonth()->toDateString();
    }

    public function getSubheading(): ?string
    {
        return __('Track ratings, review trends, risks, tasks, and performance across locations.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            self::getUrl() => __('Dashboard'),
            __('Overview'),
        ];
    }

    public function updatedPeriod(): void
    {
        if ($this->period === 'weekly') {
            $this->date_from = now()->startOfWeek()->toDateString();
            $this->date_until = now()->endOfWeek()->toDateString();
        }

        if ($this->period === 'monthly') {
            $this->date_from = now()->startOfMonth()->toDateString();
            $this->date_until = now()->endOfMonth()->toDateString();
        }
    }

    /**
     * @return array<int, string>
     */
    public function locationOptions(): array
    {
        return LocationScopedDashboardResource::locations()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int|string $id): array => [(int) $id => $name])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function overviewData(): array
    {
        $tenant = Filament::getTenant();
        $start = CarbonImmutable::parse($this->date_from ?: now()->startOfMonth())->startOfDay();
        $end = CarbonImmutable::parse($this->date_until ?: now()->endOfMonth())->endOfDay();
        $accessibleLocationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        return app(GreplioDashboardMetricsService::class)
            ->metricsForTenant($tenant, $accessibleLocationIds, $this->location_id, $start, $end);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, completed: int, total: int, percent: int, next: array<int, array<string, mixed>>}|null
     */
    public function onboardingChecklist(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return null;
        }

        $service = app(GreplioOnboardingChecklistService::class);

        if (! $service->canViewChecklist($tenant, $user)) {
            return null;
        }

        $items = $service->checklistForTenant($tenant, $user);
        $total = count($items);
        $completed = collect($items)->where('completed', true)->count();

        return [
            'items' => $items,
            'completed' => $completed,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($completed / $total) * 100),
            'next' => collect($items)->where('completed', false)->take(3)->values()->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function atRiskLocationScorecards(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return [];
        }

        return app(LocationScorecardService::class)
            ->scorecardsForAccessibleLocations($tenant, $user)
            ->filter(fn (array $scorecard): bool => $scorecard['health_label'] !== 'Healthy')
            ->sortBy('score')
            ->take(3)
            ->values()
            ->all();
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return $tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public static function getNavigationLabel(): string
    {
        return __('Overview');
    }
}
