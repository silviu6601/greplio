<?php

namespace App\Jobs;

use App\Models\Location;
use App\Services\ContinuousIntelligence\QaLocations;
use App\Services\ManagedLocationEntitlementService;
use App\Services\WeeklyManager\WeeklyManagerService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunWeeklyManagerCycle implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** Reading competitor websites and asking the model take longer than a default job. */
    public int $timeout = 600;

    public array $backoff = [30, 120];

    public int $uniqueFor = 7200;

    public function __construct(public int $locationId, public string $trigger = 'scheduled') {}

    public function uniqueId(): string
    {
        return 'weekly-manager:'.$this->locationId.':'.$this->trigger;
    }

    public function handle(
        WeeklyManagerService $weekly,
        ManagedLocationEntitlementService $entitlement,
    ): void {
        $location = Location::query()->find($this->locationId);

        if (! $location instanceof Location) {
            return;
        }

        if (! app(QaLocations::class)->includes($location->getKey())) {
            $entitlement->enforce($location);
        }

        $weekly->run($location, $this->trigger);
    }

    public function failed(?Throwable $exception): void
    {
        if (blank($exception)) {
            return;
        }

        report($exception);
    }
}
