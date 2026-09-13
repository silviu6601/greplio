<?php

namespace App\Filament\Dashboard\Support;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioDashboardTrendService;
use App\Services\Greplio\GreplioExecutiveDashboardService;
use Filament\Facades\Filament;

/**
 * Step 24A — shared context for the at-a-glance executive dashboard widgets.
 */
trait InteractsWithExecutiveDashboard
{
    protected function dashboardTenant(): ?Tenant
    {
        /** @var Tenant|null $tenant */
        $tenant = Filament::getTenant();

        return $tenant;
    }

    protected function dashboardUser(): ?User
    {
        /** @var User|null $user */
        $user = auth()->user();

        return $user;
    }

    /**
     * @return array<int, int>
     */
    protected function dashboardLocationIds(): array
    {
        return LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();
    }

    protected function executiveDashboard(): GreplioExecutiveDashboardService
    {
        return app(GreplioExecutiveDashboardService::class);
    }

    protected function normalizeTrendPeriod(?string $period): string
    {
        $period = (string) $period;

        return GreplioDashboardTrendService::isValidPeriod($period)
            ? $period
            : GreplioDashboardTrendService::DEFAULT_PERIOD;
    }
}
