<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\AnalyzeContentOpportunitiesJob;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 29A — queue the async Content Ideas analysis for locations whose idea
 * pool is missing or no longer matches the grounded business inputs.
 *
 * No provider call happens here: the command only dispatches the fingerprinted
 * job onto the existing intelligence queue.
 */
#[Signature('greplio:content-ideas:queue-stale {--tenant-id= : Tenant to backfill} {--location-id= : Optional single location} {--dry-run : List the stale locations without dispatching}')]
#[Description('Dispatch the async Content Ideas analysis for locations with a stale or empty idea pool.')]
class GreplioContentIdeasQueueStaleCommand extends Command
{
    public function handle(ContentOpportunityPoolService $pool): int
    {
        $tenantId = (int) $this->option('tenant-id');
        $tenant = $tenantId > 0 ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null) {
            $this->error('--tenant-id is required and must exist.');

            return self::FAILURE;
        }

        $locationId = (int) $this->option('location-id');
        $stale = $pool->staleLocationIds($tenant, $locationId > 0 ? $locationId : null);

        $this->line('stale_locations: '.count($stale));

        if ($stale === []) {
            return self::SUCCESS;
        }

        if ((bool) $this->option('dry-run')) {
            $this->line('dry_run: yes (no jobs dispatched)');

            return self::SUCCESS;
        }

        foreach ($stale as $id) {
            AnalyzeContentOpportunitiesJob::dispatch($id);
        }

        $this->line('dispatched: '.count($stale));

        return self::SUCCESS;
    }
}
