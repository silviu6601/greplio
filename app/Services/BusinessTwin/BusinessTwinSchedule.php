<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessAiState;
use App\Models\BusinessTwinRun;
use App\Models\Location;
use App\Services\ManagedLocationEntitlementService;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** When each connected business is collected: once per local day, early and staggered, each operation on its own. */
class BusinessTwinSchedule
{
    public const COLLECTION = ['authorized_profile', 'public_profile', 'public_reviews', 'authorized_reviews'];

    public const INTELLIGENCE = ['intelligence', 'review_drafts'];

    /** An operation that keeps failing is left until the next day. */
    public const DAILY_ATTEMPTS = 3;

    public const RETRY_MINUTES = 60;

    /**
     * Not to be asked for again today. A submission whose outcome is unknown is never resent,
     * and one still open is finished by reconciliation.
     */
    private const DONE = ['completed', 'partial', 'skipped', 'submit_unknown', ...BusinessTwinRun::OPEN];

    public function __construct(
        private readonly SimulatedExecutionGuard $simulation,
        private readonly ManagedLocationEntitlementService $entitlement,
    ) {}

    public function eligible(Location $location): bool
    {
        return $location->isGoogleConnected()
            && ! $this->simulation->isIsolatedSimulation($location)
            && ! BusinessAiState::query()->where('location_id', $location->getKey())->first()?->isPaused()
            && (! config('services.business_twin.require_subscription', false) || $this->entitlement->isEntitled($location));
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

    /** @return Collection<int, BusinessTwinRun> today's scheduled or first-time attempts, newest first */
    private function today(Location $location, Carbon $day): Collection
    {
        return BusinessTwinRun::query()->where('location_id', $location->getKey())->where('google_location_id', $location->google_location_id)
            ->where('requested_at', '>=', $day->copy()->startOfDay()->utc())->latest('id')->get();
    }

    /** Whether this operation already has today's answer. */
    public function done(Location $location, string $operation): bool
    {
        return $this->today($location, now($this->timezone($location)))
            ->where('operation', $operation)->whereIn('trigger', ['onboarding', 'daily'])
            ->contains(fn (BusinessTwinRun $run): bool => in_array($run->status, self::DONE, true));
    }

    /**
     * Collection operations still owed today, with the earliest moment each may be tried.
     *
     * @return array<string, ?Carbon>
     */
    public function pending(Location $location, Carbon $day): array
    {
        $runs = $this->today($location, $day)->whereIn('trigger', ['onboarding', 'daily'])->groupBy('operation');
        $pending = [];

        foreach (self::COLLECTION as $operation) {
            $attempts = $runs->get($operation, collect());

            if ($attempts->contains(fn (BusinessTwinRun $run): bool => in_array($run->status, self::DONE, true))
                || $attempts->where('status', 'failed')->count() >= self::DAILY_ATTEMPTS) {
                continue;
            }
            $last = $attempts->first();
            $pending[$operation] = $last === null ? null : ($last->completed_at ?? $last->requested_at)->copy()->addMinutes(self::RETRY_MINUTES);
        }

        return $pending;
    }

    /** Due for the rest of the day once the slot passes, so a missed scheduler run or a failure catches up. */
    public function due(Location $location): bool
    {
        if (! $this->eligible($location)) {
            return false;
        }
        $now = now($this->timezone($location));

        return $now->gte($this->slot($location, $now))
            && collect($this->pending($location, $now))->contains(fn (?Carbon $from): bool => $from === null || $from->lte(now()));
    }

    /** Whether today's analysis or reply drafts failed and may be tried again. */
    public function intelligenceDue(Location $location): bool
    {
        if (! $this->eligible($location)) {
            return false;
        }
        $runs = $this->today($location, now($this->timezone($location)))->whereIn('operation', self::INTELLIGENCE)->groupBy('operation');

        return $runs->contains(function (Collection $attempts): bool {
            $last = $attempts->first();

            return in_array($last->status, ['failed', 'partial'], true)
                && $attempts->whereIn('status', ['failed', 'partial'])->count() < self::DAILY_ATTEMPTS
                && ($last->completed_at ?? $last->requested_at)->lte(now()->subMinutes(self::RETRY_MINUTES));
        });
    }

    public function next(Location $location): ?Carbon
    {
        if (! $this->eligible($location)) {
            return null;
        }
        $now = now($this->timezone($location));
        $pending = $this->pending($location, $now);

        if ($pending !== []) {
            $retry = collect($pending)->map(fn (?Carbon $from): Carbon => $from ?? now())->min();

            return $this->slot($location, $now)->max($retry)->max($now)->utc();
        }

        return $this->slot($location, $now->copy()->addDay())->utc();
    }
}
