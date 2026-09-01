<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Outcomes\GreplioOutcomeSnapshotService;
use Illuminate\Console\Command;

/**
 * Step 17A — refresh periodic outcome snapshots (metrics only).
 *
 * Zero provider calls, zero AI. Idempotent: due periods only.
 */
class GreplioOutcomeRefreshCommand extends Command
{
    protected $signature = 'greplio:outcome:refresh
        {--tenant=* : Optional tenant id(s); empty = all tenants}';

    protected $description = 'Refresh due weekly/monthly outcome snapshots (Step 17A)';

    public function handle(): int
    {
        $tenantIds = array_map('intval', $this->option('tenant'));
        $query = Tenant::query();
        if ($tenantIds !== []) {
            $query->whereIn('id', $tenantIds);
        }

        $updated = 0;
        foreach ($query->get() as $tenant) {
            $locationIds = Location::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            if ($locationIds === []) {
                continue;
            }
            $updated += app(GreplioOutcomeSnapshotService::class)->refreshIfDue($tenant, $locationIds)['created'];
        }

        $this->line(sprintf('OUTCOME_REFRESH: %d snapshot(s) created. 0 provider calls, 0 AI calls.', $updated));

        return self::SUCCESS;
    }
}
