<?php

namespace App\Filament\Dashboard\Widgets;

use App\Constants\LocationStatus;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Step 29D — the only thing worth keeping from the old Content Manager block:
 * a real publication blocker. When every location can publish, this widget
 * renders nothing at all.
 */
class GooglePostConnectionNotice extends Widget
{
    protected string $view = 'filament.dashboard.widgets.google-post-connection-notice';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /**
     * @return array{count: int, locations: array<int, string>, url: string}|null
     */
    public function notice(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Tenant || $user === null) {
            return null;
        }

        $locationIds = app(LocationAccessService::class)
            ->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        if ($locationIds === []) {
            return null;
        }

        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('id')
            ->get();

        if ($locations->isEmpty()) {
            return null;
        }

        $decisions = app(GoogleContentManagerDecisionService::class);
        $blocked = $locations
            ->reject(fn (Location $location): bool => $decisions->hasVerifiedDestinationFor($location))
            ->values();

        if ($blocked->isEmpty()) {
            return null;
        }

        return [
            'count' => $blocked->count(),
            'locations' => $blocked->pluck('name')->map(fn (mixed $name): string => (string) $name)->all(),
            'url' => $blocked->count() === 1
                ? LocationResource::getUrl('connect-google', ['record' => $blocked->first()], true, 'dashboard', tenant: $tenant)
                : LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ];
    }
}
