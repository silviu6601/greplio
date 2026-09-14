<?php

namespace App\Filament\Dashboard\Widgets;

use App\Constants\GreplioGoLiveState;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Services\Greplio\Activation\LocationActivationSummaryService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * Step 24H.1 — bounded, lifecycle-aware activation card.
 *
 * Appears only while at least one accessible location still needs activation,
 * and disappears once every location is ready. It never replaces the existing
 * onboarding widget and it performs no writes, provider calls or AI calls.
 */
class GreplioActivationStatusWidget extends Widget
{
    protected string $view = 'filament.dashboard.widgets.greplio-activation-status-widget';

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    /**
     * @return array{summary: array<string, mixed>, location: Location}|null
     */
    public function activation(): ?array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return null;
        }

        /** @var Collection<int, Location> $locations */
        $locations = LocationScopedDashboardResource::locations()
            ->orderBy('name')
            ->get();

        if ($locations->isEmpty()) {
            return null;
        }

        $service = app(LocationActivationSummaryService::class);

        foreach ($locations as $location) {
            $summary = $service->forLocation($location);

            if ($summary['status'] !== LocationActivationSummaryService::STATUS_READY) {
                return [
                    'summary' => $summary,
                    'location' => $location,
                    'tenant_live' => self::tenantIsLive(),
                    'locations_url' => LocationResource::getUrl('index', tenant: $tenant),
                ];
            }
        }

        return null;
    }

    private static function tenantIsLive(): bool
    {
        $state = Filament::getTenant()?->getAttribute('go_live_state');

        return in_array($state, [
            GreplioGoLiveState::ACTIVATION_QUEUED,
            GreplioGoLiveState::ACTIVATING,
            GreplioGoLiveState::LIVE,
            GreplioGoLiveState::LIVE_WITH_EXCEPTIONS,
        ], true);
    }

    public static function canView(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }
}
