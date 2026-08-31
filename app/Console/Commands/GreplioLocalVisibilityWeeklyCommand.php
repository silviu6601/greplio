<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Jobs\Greplio\RunLocalVisibilitySnapshotForLocationJob;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;

/**
 * Step 4A.2 — conservative weekly dual-origin local visibility dispatcher.
 *
 * Registered behind the GREPLIO_LOCAL_VISIBILITY_ENABLED gate only
 * (production default false). When disabled the command exits immediately
 * with zero provider calls. When enabled it queues one bounded, unique,
 * tenant+location scoped snapshot job per eligible location; each job
 * observes BOTH canonical origins (near-premises + market reference) with a
 * hard bound of 5 terms x 2 origins = 10 observations/location/week; a
 * failing location never fails the tenant.
 */
class GreplioLocalVisibilityWeeklyCommand extends Command
{
    protected $signature = 'greplio:local-visibility:weekly
        {--tenant=* : Optional tenant UUID override(s); empty = configured allowlist/all}';

    protected $description = 'Dispatch weekly local visibility snapshot jobs (Step 4A.1, gated)';

    public function handle(): int
    {
        if (! (bool) config('services.greplio.local_visibility.enabled', false)) {
            $this->line('LOCAL_VISIBILITY_WEEKLY: DISABLED (gate GREPLIO_LOCAL_VISIBILITY_ENABLED=false). 0 provider calls.');

            return self::SUCCESS;
        }

        $tenantIds = $this->eligibleTenantIds();
        if ($tenantIds === []) {
            $this->line('LOCAL_VISIBILITY_WEEKLY: NO_ELIGIBLE_TENANTS. 0 provider calls.');

            return self::SUCCESS;
        }

        $dispatched = 0;
        foreach ($tenantIds as $tenantId) {
            $locations = Location::query()
                ->where('tenant_id', $tenantId)
                ->where('status', LocationStatus::ACTIVE)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->pluck('id');

            foreach ($locations as $locationId) {
                Queue::push(new RunLocalVisibilitySnapshotForLocationJob((int) $tenantId, (int) $locationId));
                $dispatched++;
            }
        }

        $this->line(sprintf('LOCAL_VISIBILITY_WEEKLY: DISPATCHED %d location job(s). Provider observations bounded per job (max 5 terms x 2 origins = 10/location).', $dispatched));

        return self::SUCCESS;
    }

    /**
     * @return array<int, int>
     */
    private function eligibleTenantIds(): array
    {
        $overrideUuids = array_values(array_filter(array_map(
            fn (mixed $uuid): string => trim((string) $uuid),
            (array) $this->option('tenant'),
        )));

        $allowlist = $overrideUuids !== []
            ? $overrideUuids
            : array_values(array_filter(array_map(
                'trim',
                (array) config('services.greplio.local_visibility.tenant_allowlist', []),
            )));

        $query = Tenant::query();
        if ($allowlist !== []) {
            $query->whereIn('uuid', $allowlist);
        }

        /** @var array<int, int> $ids */
        $ids = $query->pluck('id')->all();

        return $ids;
    }
}
