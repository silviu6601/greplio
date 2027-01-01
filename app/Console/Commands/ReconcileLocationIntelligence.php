<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use Illuminate\Console\Command;

class ReconcileLocationIntelligence extends Command
{
    protected $signature = 'intelligence:reconcile {location : The location id to reconcile}';

    protected $description = 'Reprocess one location\'s retained intelligence under the current classification rules without purchasing new provider results';

    public function handle(ContinuousIntelligenceService $service): int
    {
        $location = Location::query()->find($this->argument('location'));

        if ($location === null) {
            $this->error('Location not found.');

            return self::FAILURE;
        }

        $result = $service->reconcile($location);
        $this->info("Reconciled {$result['opportunities']} opportunities.");
        $this->line((string) json_encode($result['freshness'], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
