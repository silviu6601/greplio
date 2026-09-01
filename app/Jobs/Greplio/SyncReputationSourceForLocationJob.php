<?php

namespace App\Jobs\Greplio;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ReputationSources\MultiSourceReviewSyncService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Step 14A — canonical per-source sync job (idempotent; unique per
 * tenant+location+source; worker retry never duplicates reviews).
 */
class SyncReputationSourceForLocationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $tenantId,
        public int $locationId,
        public string $source,
    ) {}

    public function handle(MultiSourceReviewSyncService $sync): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $location = Location::query()->find($this->locationId);
        if ($tenant === null || $location === null) {
            return;
        }

        $sync->syncForLocation($tenant, $location, $this->source);
    }

    public function uniqueId(): string
    {
        return 'reputation-source:'.$this->tenantId.':'.$this->locationId.':'.$this->source;
    }
}
