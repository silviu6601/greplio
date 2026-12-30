<?php

namespace App\Console\Commands;

use App\Constants\GoogleConnectionStatus;
use App\Models\Location;
use App\Services\LocationAnalysisService;
use Illuminate\Console\Command;

/**
 * Starts the first growth analysis for connected businesses that do not have one
 * yet, without any customer page visit. Idempotent: a running or finished
 * analysis is never bought twice.
 */
class StartConnectedAnalyses extends Command
{
    protected $signature = 'greplio:start-connected-analyses';

    protected $description = 'Start the automatic first analysis for every ready connected business';

    public function handle(LocationAnalysisService $analysis): int
    {
        $started = 0;

        Location::query()
            ->where('google_connection_status', GoogleConnectionStatus::CONNECTED->value)
            ->whereNotNull('google_location_id')
            ->chunkById(100, function ($locations) use ($analysis, &$started): void {
                foreach ($locations as $location) {
                    if (! in_array($analysis->state($location), [LocationAnalysisService::NOT_STARTED, LocationAnalysisService::NEEDS_PROFILE], true)) {
                        continue;
                    }
                    $state = $analysis->startInBackground($location);
                    if ($state === LocationAnalysisService::PREPARING || $state === LocationAnalysisService::READY) {
                        $started++;
                    }
                }
            });

        $this->info("Started {$started} connected analysis/analyses.");

        return self::SUCCESS;
    }
}
