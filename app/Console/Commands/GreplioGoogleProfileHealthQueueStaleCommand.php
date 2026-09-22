<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\AnalyzeGoogleProfileManagerJob;
use App\Models\Tenant;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueMaterializer;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Step 28B — queue the async plan analysis for locations whose stored plan is
 * missing or no longer matches the current facts, playbook and prompt version.
 *
 * No provider call happens here: the command only dispatches the fingerprinted
 * job onto the existing intelligence queue.
 */
#[Signature('greplio:google-profile-health:queue-stale {--tenant-id= : Tenant to backfill} {--all-tenants : Maintain every tenant} {--dry-run : List the stale locations without verifying or dispatching}')]
#[Description('Dispatch the async Profile Manager analysis for locations with a stale or missing plan.')]
class GreplioGoogleProfileHealthQueueStaleCommand extends Command
{
    public function handle(
        GoogleProfileManagerProductionService $plans,
        GoogleProfileHealthIssueMaterializer $materializer,
    ): int {
        $tenants = $this->tenants();

        if ($tenants->isEmpty()) {
            $this->error('--tenant-id must exist, or pass --all-tenants.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $staleTotal = 0;
        $verifiedTotal = 0;
        $reopenedTotal = 0;
        $dispatched = 0;

        foreach ($tenants as $tenant) {
            /*
             * Step 35B — verification never waits for the AI. Predicate truth is
             * refreshed for every location on every run, so verified-fixed and
             * reopened detection stay current even when the plan is stale or its
             * refresh failed.
             */
            if (! $dryRun) {
                $verified = $materializer->materializeTenant((int) $tenant->getKey());
                $verifiedTotal += (int) $verified['verified'];
                $reopenedTotal += (int) $verified['reopened'];
            }

            $stale = $plans->staleLocationIds($tenant);
            $staleTotal += count($stale);

            $this->line('tenant_id: '.$tenant->id.' stale_locations: '.count($stale));

            if ($dryRun || $stale === []) {
                continue;
            }

            foreach ($stale as $locationId) {
                AnalyzeGoogleProfileManagerJob::dispatch($locationId);
                $dispatched++;
            }
        }

        $this->line('stale_locations: '.$staleTotal);
        $this->line('verified_fixed: '.$verifiedTotal);
        $this->line('reopened: '.$reopenedTotal);
        $this->line('dry_run: '.($dryRun ? 'yes (no issues verified, no jobs dispatched)' : 'no'));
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
