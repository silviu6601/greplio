<?php

namespace App\Console\Commands;

use App\Constants\GoogleConnectionStatus;
use App\Jobs\PrepareTwinIntelligence;
use App\Jobs\SyncBusinessTwin;
use App\Models\Location;
use App\Services\BusinessTwin\BusinessTwinSchedule;
use Illuminate\Console\Command;

class DispatchDailyBusinessTwin extends Command
{
    protected $signature = 'business-twin:dispatch-daily';

    protected $description = 'Queue the daily collection for every connected business that is due. The scheduler never calls a provider itself.';

    public function handle(BusinessTwinSchedule $schedule): int
    {
        $queued = 0;
        Location::query()->where('google_connection_status', GoogleConnectionStatus::CONNECTED->value)->whereNotNull('google_location_id')
            ->chunkById(100, function ($locations) use ($schedule, &$queued): void {
                foreach ($locations as $location) {
                    if ($schedule->due($location)) {
                        SyncBusinessTwin::dispatch($location->getKey(), 'daily');
                        $queued++;
                    } elseif ($schedule->intelligenceDue($location)) {
                        PrepareTwinIntelligence::dispatch($location->getKey(), 'daily')->onQueue('ai');
                        $queued++;
                    }
                }
            });
        $this->info("Queued {$queued} daily business collection(s).");

        return self::SUCCESS;
    }
}
