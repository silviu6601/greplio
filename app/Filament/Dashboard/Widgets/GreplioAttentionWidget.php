<?php

namespace App\Filament\Dashboard\Widgets;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\GreplioDashboardMetricsService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

class GreplioAttentionWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-attention-widget';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 2;

    protected ?string $pollingInterval = null;

    /**
     * @return array<string, mixed>
     */
    public function dashboardData(): array
    {
        return app(GreplioDashboardMetricsService::class)->metricsForTenant(
            Filament::getTenant(),
            LocationScopedDashboardResource::locationIds()->map(fn (int|string $id): int => (int) $id)->all(),
        );
    }

    public static function canView(): bool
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
}
