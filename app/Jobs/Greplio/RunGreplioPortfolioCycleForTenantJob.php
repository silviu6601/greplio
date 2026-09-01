<?php

namespace App\Jobs\Greplio;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Portfolio\GreplioPortfolioOperatingCycleService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Step 13A — one main portfolio cycle per tenant (ShouldBeUnique; coalesces
 * duplicate triggers). Contains no domain logic; delegates to the cycle
 * coordinator which calls canonical specialist managers.
 */
class RunGreplioPortfolioCycleForTenantJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $tenantId,
        public string $triggerType = 'scheduled',
    ) {}

    public function handle(GreplioPortfolioOperatingCycleService $cycle): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $cycle->run($tenant, $locationIds, dryRun: false, triggerType: $this->triggerType);
    }

    public function uniqueId(): string
    {
        return 'greplio-portfolio-cycle:'.$this->tenantId;
    }
}
