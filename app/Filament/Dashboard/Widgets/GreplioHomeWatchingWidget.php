<?php

namespace App\Filament\Dashboard\Widgets;

use App\Models\Tenant;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 36B.4 — the "watching / latest report" half of the Step 36B.2 value
 * block, split out so the Performance matrix can sit between "what Greplio
 * handled" and the closing status sections (same orchestration service, same
 * data, no new calculation path).
 */
class GreplioHomeWatchingWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-home-watching';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 30;

    protected static bool $isLazy = false;

    /** Step 36B.2 — these sections always own a full row. */
    public function getColumnSpan(): int|string|array
    {
        return 'full';
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function brief(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return ['watching' => [], 'latest_report' => null];
        }

        return app(DashboardOrchestrationService::class)->brief($tenant, auth()->user());
    }
}
