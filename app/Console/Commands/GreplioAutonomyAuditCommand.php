<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioAutonomyExecutor;
use Illuminate\Console\Command;

/**
 * Step 10A — controlled autonomy audit (dry run only, zero writes).
 */
class GreplioAutonomyAuditCommand extends Command
{
    protected $signature = 'greplio:autonomy:audit
        {--tenant= : Tenant UUID (required)}
        {--tenant-id= : Numeric tenant id alternative}
        {--location-id= : Single location id (optional)}';

    protected $description = 'Audit eligible autonomous actions and their effective policies (no execution)';

    public function handle(GreplioAutonomyExecutor $executor): int
    {
        $tenant = $this->resolveTenant();

        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when(filled($this->option('location-id')), fn ($query) => $query->where('id', (int) $this->option('location-id')))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $summary = $executor->run($tenant, $locationIds, dryRun: true);

        $this->line(sprintf(
            'AUTONOMY AUDIT (dry-run): candidates=%d allowed=%d approval_required=%d blocked=%d unsupported=%d',
            $summary['candidates'],
            $summary['allowed'],
            $summary['approval_required'],
            $summary['blocked'],
            $summary['unsupported'],
        ));

        foreach ($summary['rows'] as $row) {
            $this->line(sprintf(
                '  %s · loc=%s · %s · policy=%s/%s · decision=%s · %s',
                $row['action_type'],
                (string) ($row['location_id'] ?? '-'),
                (string) ($row['resource_type'] ?? '-').'#'.(string) ($row['resource_id'] ?? '-'),
                $row['effective_policy']['mode'] ?? '-',
                $row['policy_source'] ?? '-',
                $row['execution_decision'],
                $row['decision_reason'] ?? '',
            ));
        }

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
