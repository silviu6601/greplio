<?php

namespace App\Jobs;

use App\Models\Location;
use App\Services\BusinessTwin\BusinessTwinSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Kept apart from the connection itself: a provider failure here never disconnects Google. */
class SyncBusinessTwin implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $locationId, public string $trigger = 'onboarding') {}

    public function uniqueId(): string
    {
        return 'business-twin:'.$this->locationId;
    }

    public function handle(BusinessTwinSync $sync): void
    {
        $location = Location::query()->find($this->locationId);

        if ($location !== null) {
            $sync->sync($location, $this->trigger);
        }
    }
}
