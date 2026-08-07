<?php

namespace App\Console\Commands\Greplio;

use App\Models\Location;
use App\Services\Greplio\LocationSetupReadinessService;
use Illuminate\Console\Command;

class LocationReadinessCommand extends Command
{
    protected $signature = 'greplio:location-readiness
                            {--tenant= : Tenant ID}
                            {--tenant-id= : Tenant ID (alias)}
                            {--location= : Specific location ID}';

    protected $description = 'Check location setup readiness';

    public function handle(LocationSetupReadinessService $service): int
    {
        $tenantId = (int) ($this->option('tenant') ?: $this->option('tenant-id') ?: 0);
        $locationId = $this->option('location');

        $query = Location::query()->with('externalLocationIdentities');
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
            $r = $service->check($loc);
            $this->info("{$r['location_name']}: {$r['overall']} ({$r['ready_count']}/{$r['needs_setup_count']} ready/needs)");
            foreach ($r['checks'] as $c) {
                $icon = $c['status'] === 'ready' ? '✓' : '✗';
                $this->line("  {$icon} {$c['label']}: {$c['explanation']}");
            }
            $this->newLine();
        }

        return self::SUCCESS;
    }
}
