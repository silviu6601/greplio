<?php

namespace App\Console\Commands\Greplio;

use App\Models\Location;
use App\Services\Greplio\LocationInitialSetupSyncService;
use Illuminate\Console\Command;

class LocationInitialSetupSyncCommand extends Command
{
    protected $signature = 'greplio:location-initial-setup-sync
                            {--tenant= : Tenant ID}
                            {--tenant-id= : Tenant ID (alias)}
                            {--location= : Specific location ID}
                            {--dry-run : Preview only, do not dispatch}';

    protected $description = 'Start initial setup sync for locations';

    public function handle(LocationInitialSetupSyncService $svc): int
    {
        $tenantId = (int) ($this->option('tenant') ?: $this->option('tenant-id') ?: 0);
        $locationId = $this->option('location');
        $dryRun = $this->option('dry-run');

        $query = Location::query();
        if ($tenantId > 0) {
            $query->where('tenant_id', $tenantId);
        }
        if ($locationId) {
            $query->where('id', (int) $locationId);
        }

        $locations = $query->get();
        if ($locations->isEmpty()) {
            $this->warn('No locations found.');

            return self::SUCCESS;
        }

        foreach ($locations as $loc) {
            if ($dryRun) {
                $plan = $svc->plan($loc);
                $this->info("{$plan['location_name']}: ".($plan['can_start'] ? 'Ready' : 'Blocked'));
                foreach ($plan['steps'] ?? [] as $s) {
                    $this->line('  '.($s['status'] === 'ready_to_queue' ? '>' : 'x')." {$s['label']}: {$s['reason']}");
                }
            } else {
                $result = $svc->dispatch($loc);
                $this->info("{$loc->name}: ".($result['started'] ? "Dispatched {$result['dispatched']} jobs" : 'Blocked'));
            }
        }

        if ($dryRun) {
            $this->warn('Dry run — nothing dispatched.');
        }

        return self::SUCCESS;
    }
}
