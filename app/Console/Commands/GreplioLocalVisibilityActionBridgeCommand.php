<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use Illuminate\Console\Command;

/**
 * Step 4C — controlled Visibility Action Bridge run.
 *
 * Requires explicit tenant scope. --dry-run computes the routing contract
 * without creating any candidate/handoff state. The bridge never calls
 * providers or AI and never executes work; existing managers own execution.
 */
class GreplioLocalVisibilityActionBridgeCommand extends Command
{
    protected $signature = 'greplio:local-visibility:action-bridge
        {--tenant= : Tenant UUID to scope to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}
        {--location-id= : Single location id (optional)}
        {--dry-run : Print the routing contract without any internal writes}
        {--limit=10 : Maximum locations to route this run}';

    protected $description = 'Route Local Visibility opportunities to existing managers (Step 4C, deterministic, no AI/provider calls)';

    public function handle(LocalVisibilityActionBridgeService $bridge): int
    {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $query = Location::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('name');

        if (filled($this->option('location-id'))) {
            $query->where('id', (int) $this->option('location-id'));
        }

        $locationIds = $query->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->take(max(1, (int) $this->option('limit')))
            ->all();

        $dryRun = (bool) $this->option('dry-run');
        $rows = $bridge->routeForLocations($tenant, $locationIds, allowWrites: ! $dryRun);

        foreach ($rows as $row) {
            $this->line(sprintf(
                '[%s] %s · %s · %s%s',
                strtoupper((string) $row['action_state']),
                (string) $row['target_location_id'],
                (string) $row['action_owner'],
                (string) $row['action_type'],
                $row['target_resource_id'] !== null ? ' · RESOURCE#'.$row['target_resource_id'] : '',
            ));
            $this->line('  '.($row['action_reason'] ?? ''));
            if ($row['human_reason'] !== null) {
                $this->line('  HUMAN: '.$row['human_reason']);
            }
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
