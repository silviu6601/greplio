<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoLive\GreplioOwnerReconciliationService;
use Illuminate\Console\Command;

/**
 * Step 12A — reconcile unassigned operations tasks after owner setup.
 */
class GreplioOperationsReconcileAssignmentsCommand extends Command
{
    protected $signature = 'greplio:operations:reconcile-assignments
        {--tenant= : Tenant UUID (required)}
        {--tenant-id= : Numeric tenant id alternative}';

    protected $description = 'Recompute assignment for unassigned active business-issue tasks (Step 12A)';

    public function handle(GreplioOwnerReconciliationService $service): int
    {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>.');

            return self::FAILURE;
        }

        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $result = $service->reconcile($tenant, $locationIds);

        $this->line(sprintf(
            'RECONCILED: considered=%d assigned=%d still_unassigned=%d',
            $result['considered'],
            $result['assigned'],
            $result['still_unassigned'],
        ));

        return self::SUCCESS;
    }

    private function resolveTenant(): ?Tenant
    {
        if (filled($this->option('tenant-id'))) {
            return Tenant::query()->find((int) $this->option('tenant-id'));
        }

        if (filled($this->option('tenant'))) {
            return Tenant::query()->where('uuid', (string) $this->option('tenant'))->first();
        }

        return null;
    }
}
