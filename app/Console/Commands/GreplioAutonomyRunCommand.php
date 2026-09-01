<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioAutonomyExecutor;
use Illuminate\Console\Command;

/**
 * Step 10A — safe scoped autonomy execution.
 *
 * Never runs every tenant by default; requires explicit tenant scope.
 * --dry-run performs zero writes/executions. The global autonomy gate,
 * action-specific gates, limits, and per-run budgets are always enforced.
 */
class GreplioAutonomyRunCommand extends Command
{
    protected $signature = 'greplio:autonomy:run
        {--tenant= : Tenant UUID (required unless --all-tenants)}
        {--tenant-id= : Numeric tenant id alternative}
        {--location-id= : Single location id (optional)}
        {--dry-run : Audit only; no execution}
        {--limit= : Maximum autonomous external actions this run}
        {--all-tenants : Process every tenant (gated scheduler path)}';

    protected $description = 'Run policy-authorized autonomous actions for a scoped tenant';

    public function handle(GreplioAutonomyExecutor $executor): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = filled($this->option('limit')) ? max(1, (int) $this->option('limit')) : null;

        if ((bool) $this->option('all-tenants') && ! $dryRun) {
            if (! (bool) config('services.greplio.autonomy.enabled', false)) {
                $this->line('AUTONOMY_GATE_DISABLED — no autonomous execution (safe internal observation may continue via managers).');

                return self::SUCCESS;
            }

            foreach (Tenant::query()->orderBy('id')->get() as $tenantRow) {
                $this->runForTenant($tenantRow, $executor, $dryRun, $limit);
            }

            return self::SUCCESS;
        }

        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $this->runForTenant($tenant, $executor, $dryRun, $limit);

        return self::SUCCESS;
    }

    private function runForTenant(Tenant $tenant, GreplioAutonomyExecutor $executor, bool $dryRun, ?int $limit): void
    {
        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when(filled($this->option('location-id')), fn ($query) => $query->where('id', (int) $this->option('location-id')))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $summary = $executor->run($tenant, $locationIds, dryRun: $dryRun, maxActions: $limit);

        $this->line(sprintf(
            'AUTONOMY tenant=%s %s: candidates=%d allowed=%d approval_required=%d blocked=%d executed=%d failed=%d deferred=%d',
            $tenant->uuid,
            $dryRun ? 'DRY-RUN' : 'RUN',
            $summary['candidates'],
            $summary['allowed'],
            $summary['approval_required'],
            $summary['blocked'],
            $summary['executed'],
            $summary['failed'],
            $summary['deferred'],
        ));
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
