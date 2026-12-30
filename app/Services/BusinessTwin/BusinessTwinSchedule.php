<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessAiState;
use App\Models\BusinessTwinRun;
use App\Models\Location;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use DateTimeZone;
use Illuminate\Support\Carbon;

/** When each connected business is collected: once per local day, early and staggered. */
class BusinessTwinSchedule
{
    public function __construct(private readonly SimulatedExecutionGuard $simulation) {}

    public function eligible(Location $location): bool
    {
        return $location->isGoogleConnected()
            && ! $this->simulation->isIsolatedSimulation($location)
            && ! BusinessAiState::query()->where('location_id', $location->getKey())->first()?->isPaused();
    }

    /** Taken from the listing's country and longitude, because Google gives no time zone. */
    public function timezone(Location $location): string
    {
        $version = app(BusinessTwinService::class)->latest($location);
        $country = strtoupper((string) data_get($version?->public_profile, 'location.address_info.country_code'));
        $zones = strlen($country) === 2 ? DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country) : [];

        if ($zones === []) {
            return (string) config('app.timezone', 'UTC');
        }
        $longitude = data_get($version->public_profile, 'location.longitude');

        if (count($zones) === 1 || ! is_numeric($longitude)) {
            return $zones[0];
        }

        return collect($zones)->sortBy(fn (string $zone): float => abs((new DateTimeZone($zone))->getLocation()['longitude'] - (float) $longitude))->first();
    }

    public function localDate(Location $location): string
    {
        return now($this->timezone($location))->toDateString();
    }

    /** Between 03:00 and 07:00 local time, spread by business. */
    private function slot(Location $location, Carbon $day): Carbon
    {
        return $day->copy()->startOfDay()->addHours(3 + $location->getKey() % 4)->addMinutes($location->getKey() * 7 % 60);
    }

    private function collectedOn(Location $location, Carbon $day): bool
    {
        return BusinessTwinRun::query()->where('location_id', $location->getKey())->where('google_location_id', $location->google_location_id)
            ->where('operation', 'public_profile')->whereIn('trigger', ['onboarding', 'daily'])
            ->where('requested_at', '>=', $day->copy()->startOfDay()->utc())->exists();
    }

    /** Due for the rest of the day once the slot passes, so a missed scheduler run catches up. */
    public function due(Location $location): bool
    {
        if (! $this->eligible($location)) {
            return false;
        }
        $now = now($this->timezone($location));

        return $now->gte($this->slot($location, $now)) && ! $this->collectedOn($location, $now);
    }

    public function next(Location $location): ?Carbon
    {
        if (! $this->eligible($location)) {
            return null;
        }
        $now = now($this->timezone($location));
        $today = $this->slot($location, $now);

        if (! $this->collectedOn($location, $now)) {
            return $today->max($now)->utc();
        }

        return $this->slot($location, $now->copy()->addDay())->utc();
    }
}
