<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\AnalyzeContentOpportunitiesJob;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Step 29A — queue the async Content Ideas analysis for locations whose idea
 * pool is missing or no longer matches the grounded business inputs.
 *
 * No provider call happens here: the command only dispatches the fingerprinted
 * job onto the existing intelligence queue.
 */
#[Signature('greplio:content-ideas:queue-stale {--tenant-id= : Tenant to backfill} {--all-tenants : Refresh every tenant} {--location-id= : Optional single location} {--suppress-overdue-days=14 : Retire active ideas whose grounded context changed and are older than this} {--dry-run : List the stale locations without dispatching}')]
#[Description('Dispatch the async Content Ideas analysis for locations with a stale or empty idea pool.')]
class GreplioContentIdeasQueueStaleCommand extends Command
{
    public function handle(ContentOpportunityPoolService $pool): int
    {
        $tenants = $this->tenants();

        if ($tenants->isEmpty()) {
            $this->error('--tenant-id must exist, or pass --all-tenants.');

            return self::FAILURE;
        }

        $locationId = (int) $this->option('location-id');
        $graceDays = max(1, (int) $this->option('suppress-overdue-days'));
        $dryRun = (bool) $this->option('dry-run');
        $dispatched = 0;
        $staleTotal = 0;
        $suppressedTotal = 0;

        foreach ($tenants as $tenant) {
            $suppressed = $dryRun ? 0 : $pool->suppressOverdue($tenant, $graceDays);
            $stale = $pool->staleLocationIds($tenant, $locationId > 0 ? $locationId : null);

            $suppressedTotal += $suppressed;
            $staleTotal += count($stale);

            $this->line('tenant_id: '.$tenant->id.' stale_locations: '.count($stale).' suppressed_overdue: '.$suppressed);

            if ($dryRun || $stale === []) {
                continue;
            }

            foreach ($stale as $id) {
                AnalyzeContentOpportunitiesJob::dispatch($id);
                $dispatched++;
            }
        }

        $this->line('stale_locations: '.$staleTotal);
        $this->line('suppressed_overdue: '.$suppressedTotal);
        $this->line('dry_run: '.($dryRun ? 'yes (no jobs dispatched)' : 'no'));
        $this->line('dispatched: '.$dispatched);

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Tenant>
     */
    private function tenants(): Collection
    {
        if ((bool) $this->option('all-tenants')) {
            return Tenant::query()->orderBy('id')->get();
        }

        $tenantId = (int) $this->option('tenant-id');

        if ($tenantId <= 0) {
            return collect();
        }

        return Tenant::query()->whereKey($tenantId)->get();
    }
}
