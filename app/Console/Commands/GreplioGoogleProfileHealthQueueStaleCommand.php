<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\AnalyzeGoogleProfileManagerJob;
use App\Models\Tenant;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 28B — queue the async plan analysis for locations whose stored plan is
 * missing or no longer matches the current facts, playbook and prompt version.
 *
 * No provider call happens here: the command only dispatches the fingerprinted
 * job onto the existing intelligence queue.
 */
#[Signature('greplio:google-profile-health:queue-stale {--tenant-id= : Tenant to backfill} {--dry-run : List the stale locations without dispatching}')]
#[Description('Dispatch the async Profile Manager analysis for locations with a stale or missing plan.')]
class GreplioGoogleProfileHealthQueueStaleCommand extends Command
{
    public function handle(GoogleProfileManagerProductionService $plans): int
    {
        $tenantId = (int) $this->option('tenant-id');
        $tenant = $tenantId > 0 ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null) {
            $this->error('--tenant-id is required and must exist.');

            return self::FAILURE;
        }

        $stale = $plans->staleLocationIds($tenant);

        $this->line('stale_locations: '.count($stale));

        if ($stale === []) {
            return self::SUCCESS;
        }

        if ((bool) $this->option('dry-run')) {
            $this->line('dry_run: yes (no jobs dispatched)');

            return self::SUCCESS;
        }

        foreach ($stale as $locationId) {
            AnalyzeGoogleProfileManagerJob::dispatch($locationId);
        }

        $this->line('dispatched: '.count($stale));

        return self::SUCCESS;
    }
}
