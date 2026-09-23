<?php

namespace App\Filament\Dashboard\Widgets;

use App\Models\Tenant;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 36B — the deterministic value proof: what Greplio handled, what changed,
 * what is being watched, and the latest persisted report.
 */
class GreplioHomeValueWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-home-value';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 20;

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
            return ['handled' => [], 'what_changed' => [], 'watching' => [], 'latest_report' => null];
        }

        return app(DashboardOrchestrationService::class)->brief($tenant, auth()->user());
    }
}
