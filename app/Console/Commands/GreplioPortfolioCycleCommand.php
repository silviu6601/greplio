<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Portfolio\GreplioPortfolioOperatingCycleService;
use Illuminate\Console\Command;

/**
 * Step 13A — safe scoped portfolio cycle.
 *
 * Coordinates canonical specialist managers per tenant. Dry-run performs
 * zero writes (except a dry-run portfolio run marker).
 */
class GreplioPortfolioCycleCommand extends Command
{
    protected $signature = 'greplio:portfolio-cycle:run
        {--tenant= : Tenant UUID (required unless --all-tenants)}
        {--tenant-id= : Numeric tenant id alternative}
        {--dry-run : Preflight only}
        {--all-tenants : Process every tenant (gated scheduler path)}';

    protected $description = 'Run the portfolio operating cycle for a scoped tenant (Step 13A)';

    public function handle(GreplioPortfolioOperatingCycleService $cycle): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ((bool) $this->option('all-tenants')) {
            foreach (Tenant::query()->orderBy('id')->get() as $tenantRow) {
                $this->runForTenant($tenantRow, $cycle, $dryRun);
            }

            return self::SUCCESS;
        }

        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>.');

            return self::FAILURE;
        }

        $this->runForTenant($tenant, $cycle, $dryRun);

        return self::SUCCESS;
    }

    private function runForTenant(Tenant $tenant, GreplioPortfolioOperatingCycleService $cycle, bool $dryRun): void
    {
        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $summary = $cycle->run($tenant, $locationIds, dryRun: $dryRun);
        $this->line(sprintf(
            'PORTFOLIO tenant=%s %s: run=%d status=%s locations=%d phases=%d failures=%d',
            $tenant->uuid,
            $dryRun ? 'DRY-RUN' : 'RUN',
            $summary['run_id'],
            $summary['status'],
            count($locationIds),
            count($summary['phases']),
            count($summary['failures']),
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
