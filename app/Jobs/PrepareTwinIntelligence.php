<?php

namespace App\Jobs;

use App\Models\BusinessTwinRun;
use App\Models\Location;
use App\Services\BusinessTwin\BusinessTwinIntelligence;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Analysis and reply drafts, after collection. */
class PrepareTwinIntelligence implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1200;

    public int $uniqueFor = 1800;

    public function __construct(public int $locationId, public string $trigger = 'daily') {}

    public function uniqueId(): string
    {
        return 'twin-intelligence:'.$this->locationId;
    }

    public function handle(BusinessTwinIntelligence $intelligence): void
    {
        $location = Location::query()->find($this->locationId);

        if ($location !== null && $location->isGoogleConnected()) {
            $intelligence->run($location, $this->trigger);
        }
    }

    public function failed(?Throwable $exception): void
    {
        BusinessTwinRun::query()->where('location_id', $this->locationId)->where('source', 'greplio')->where('status', 'processing')
            ->update(['status' => 'failed', 'error' => 'The analysis stopped before finishing.', 'completed_at' => now()]);
    }
}
