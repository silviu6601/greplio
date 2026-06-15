<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?string $navigationLabel = 'Dashboard';

    protected static bool $isDiscovered = false;

    protected string $view = 'filament.dashboard.pages.dashboard';

    public string $period = '31_days';

    public ?string $date_from = null;

    public ?string $date_until = null;

    public ?int $location_id = null;

    public function mount(): void
    {
        $this->applyPeriod();
    }

    public function getTitle(): string|Htmlable
    {
        return __('Reputation Command Center');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Track reviews, risks, location health, QR growth, tasks, and recommended actions.');
    }

    /**
     * @return array<int, mixed>
     */
    public function getWidgets(): array
    {
        return [];
    }

    public function updatedPeriod(): void
    {
        if ($this->period !== 'custom') {
            $this->applyPeriod();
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
    public function commandCenterData(): array
    {
        $tenant = Filament::getTenant();
        $start = CarbonImmutable::parse($this->date_from ?: now()->subDays(30))->startOfDay();
        $end = CarbonImmutable::parse($this->date_until ?: now())->endOfDay();
        $accessibleLocationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        return app(GreplioDashboardMetricsService::class)
            ->metricsForTenant($tenant, $accessibleLocationIds, $this->location_id, $start, $end);
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            Filament::getTenant(),
            auth()->user(),
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    private function applyPeriod(): void
    {
        $now = now();

        [$from, $until] = match ($this->period) {
            '24_hours' => [$now->copy()->subDay(), $now],
            '7_days' => [$now->copy()->subDays(6), $now],
            '90_days' => [$now->copy()->subDays(89), $now],
            default => [$now->copy()->subDays(30), $now],
        };

        $this->date_from = $from->toDateString();
        $this->date_until = $until->toDateString();
    }
}
