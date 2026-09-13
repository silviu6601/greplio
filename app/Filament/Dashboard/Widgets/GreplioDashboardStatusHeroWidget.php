<?php

namespace App\Filament\Dashboard\Widgets;

use App\Filament\Dashboard\Support\InteractsWithExecutiveDashboard;
use App\Models\Tenant;
use App\Services\Greplio\GreplioDashboardTrendService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 24A — ONE dominant status component for the executive dashboard.
 *
 * Derives its state from canonical manager/Needs You/operational-health
 * signals. No opaque score, no AI, no provider calls on render.
 */
class GreplioDashboardStatusHeroWidget extends Widget
{
    use InteractsWithExecutiveDashboard;

    protected string $view = 'filament.dashboard.widgets.greplio-dashboard-status-hero';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>
     */
    public function hero(): array
    {
        $tenant = $this->dashboardTenant();
        $user = $this->dashboardUser();

        if ($tenant === null || $user === null) {
            return [];
        }

        $locationIds = $this->dashboardLocationIds();
        $period = GreplioDashboardTrendService::DEFAULT_PERIOD;
        $service = $this->executiveDashboard();
        $status = $service->status($tenant, $user, $locationIds, $period);
        $performance = $service->performance($tenant, $locationIds, $period);
        $status['freshness'] = $this->freshnessLabel($performance['last_profile_sync_at'] ?? null);
        $status['status_line'] = $performance['status_line'] ?? null;

        return $status;
    }

    public function freshnessLabel(mixed $syncedAt): ?string
    {
        if ($syncedAt === null) {
            return null;
        }

        return __('Google data updated :when', [
            'when' => CarbonImmutable::instance($syncedAt)->diffForHumans(short: true),
        ]);
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Tenant
            && auth()->user()?->canAccessTenant($tenant) === true
            && config('services.greplio.executive_dashboard_enabled', true) === true;
    }
}
