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
                            {--dry-run : Preview only, do not start}';

    protected $description = 'Show initial setup plan for locations (dry-run by default)';

    public function handle(LocationInitialSetupSyncService $svc): int
    {
        $tenantId = (int) ($this->option('tenant') ?: $this->option('tenant-id') ?: 0);
        $locationId = $this->option('location');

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
            $plan = $svc->plan($loc);
            $this->info("{$plan['location_name']}: ".($plan['can_start'] ? 'Ready' : 'Blocked'));
            if (! $plan['can_start']) {
                foreach ($plan['blocking_issues'] as $issue) {
                    $this->line("  BLOCKED: {$issue['label']} — {$issue['explanation']}");
                }
            } else {
                foreach ($plan['steps'] as $step) {
                    $icon = $step['status'] === 'ready_to_queue' ? '>' : ($step['status'] === 'ready_after_sync' ? '~' : 'x');
                    $this->line("  {$icon} {$step['label']}: {$step['reason']}");
                }
            }
            $this->newLine();
        }

        $this->info('Dry-run only. Use the Location view page action to start actual sync.');

        return self::SUCCESS;
    }
}
