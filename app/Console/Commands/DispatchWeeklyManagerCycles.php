<?php

namespace App\Console\Commands;

use App\Constants\GoogleConnectionStatus;
use App\Jobs\RunWeeklyManagerCycle;
use App\Models\Location;
use App\Services\ContinuousIntelligence\QaLocations;
use App\Services\ManagedLocationEntitlementService;
use Illuminate\Console\Command;

class DispatchWeeklyManagerCycles extends Command
{
    protected $signature = 'greplio:dispatch-weekly-cycles {--location= : Optional single location id} {--qa : Only the development QA locations}';

    protected $description = 'Dispatch due weekly AI manager cycles for entitled, connected locations';

    public function handle(ManagedLocationEntitlementService $entitlement, QaLocations $qa): int
    {
        $query = Location::query()->where(fn ($q) => $this->option('qa')
            ? $q->whereKey($qa->ids())
            : $q->where('google_connection_status', GoogleConnectionStatus::CONNECTED->value)->orWhereKey($qa->ids()));

        if (($locationId = $this->option('location')) !== null) {
            $query->whereKey((int) $locationId);
        }

        $dispatched = 0;
        $skipped = 0;

        foreach ($query->get() as $location) {
            if (! $qa->includes((int) $location->id) && ! $entitlement->isEntitled($location)) {
                $skipped++;

                continue;
            }

            RunWeeklyManagerCycle::dispatch($location->getKey(), 'scheduled');
            $dispatched++;
            $this->info("Location {$location->getKey()}: weekly cycle queued.");
        }

        $this->info("Dispatched {$dispatched}; skipped {$skipped}.");

        return self::SUCCESS;
    }
}
