<?php

namespace App\Console\Commands;

use App\Constants\GoogleConnectionStatus;
use App\Models\Location;
use App\Services\ManagedLocationEntitlementService;
use App\Services\WeeklyManager\WeeklyManagerService;
use Illuminate\Console\Command;
use Throwable;

class DispatchWeeklyManagerCycles extends Command
{
    protected $signature = 'greplio:dispatch-weekly-cycles {--location= : Optional single location id}';

    protected $description = 'Dispatch due weekly AI manager cycles for entitled, connected locations';

    public function handle(
        WeeklyManagerService $weekly,
        ManagedLocationEntitlementService $entitlement,
    ): int {
        $query = Location::query()
            ->where('google_connection_status', GoogleConnectionStatus::CONNECTED->value);

        if (($locationId = $this->option('location')) !== null) {
            $query->whereKey((int) $locationId);
        }

        $dispatched = 0;
        $skipped = 0;

        foreach ($query->get() as $location) {
            if (! $entitlement->isEntitled($location)) {
                $skipped++;

                continue;
            }

            try {
                $cycle = $weekly->run($location, 'scheduled');
                $dispatched++;
                $this->info("Location {$location->getKey()}: cycle {$cycle->uuid}");
            } catch (Throwable $exception) {
                $skipped++;
                $this->warn("Location {$location->getKey()}: {$exception->getMessage()}");
            }
        }

        $this->info("Dispatched {$dispatched}; skipped {$skipped}.");

        return self::SUCCESS;
    }
}
