<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Services\WeeklyManager\WeeklyManagerService;
use Illuminate\Console\Command;

class RunWeeklyManagerCycle extends Command
{
    protected $signature = 'greplio:run-weekly-cycle {location : Location id}';

    protected $description = 'Run one manually labelled weekly AI manager cycle for a location';

    public function handle(WeeklyManagerService $service): int
    {
        $location = Location::query()->findOrFail((int) $this->argument('location'));
        $cycle = $service->run($location, 'manual');
        $this->info(json_encode([
            'cycle_id' => $cycle->getKey(),
            'uuid' => $cycle->uuid,
            'summary' => $cycle->summary,
            'activity' => $cycle->activity,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
