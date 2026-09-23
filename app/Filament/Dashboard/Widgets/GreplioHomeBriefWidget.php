<?php

namespace App\Filament\Dashboard\Widgets;

use App\Models\Tenant;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 36B — Home is a manager briefing: what needs you and what Greplio has
 * already prepared, above the fold. The orchestration service owns the truth.
 */
class GreplioHomeBriefWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-home-brief';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    /** Step 36B.2 — these sections always own a full row. */
    public function getColumnSpan(): int|string|array
    {
        return 'full';
    }

    public ?int $locationId = null;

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
            return ['header' => [], 'needs_you' => [], 'ready_for_you' => [], 'watching' => []];
        }

        return app(DashboardOrchestrationService::class)->brief($tenant, auth()->user(), $this->locationId);
    }

    /**
     * @return array<int, string>
     */
    public function locationOptions(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return [];
        }

        return $tenant->locations()->orderBy('name')->pluck('name', 'id')->all();
    }

    public function selectLocation(string $locationId): void
    {
        $this->locationId = $locationId === '' ? null : (int) $locationId;
    }
}
