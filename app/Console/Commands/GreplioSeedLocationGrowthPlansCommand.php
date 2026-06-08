<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class GreplioSeedLocationGrowthPlansCommand extends Command
{
    protected $signature = 'greplio:seed-location-growth-plans
        {--tenant-id= : Tenant id}
        {--location-id= : Location id}
        {--all-tenants : Process all tenants}
        {--dry-run : Count only without writes}';

    protected $description = 'Create blank Location Growth Plans for active locations without inventing offers or events.';

    public function handle(): int
    {
        if (! ((bool) $this->option('all-tenants') || filled($this->option('tenant-id')))) {
            $this->error('Provide --tenant-id or --all-tenants.');

            return self::FAILURE;
        }

        $counts = [
            'locations_checked' => 0,
            'plans_created' => 0,
            'existing_plans_skipped' => 0,
            'inactive_locations_skipped' => 0,
        ];

        $this->locations()->chunkById(50, function ($locations) use (&$counts): void {
            foreach ($locations as $location) {
                $counts['locations_checked']++;

                if ($location->status !== LocationStatus::ACTIVE) {
                    $counts['inactive_locations_skipped']++;

                    continue;
                }

                $exists = LocationGrowthPlan::query()
                    ->where('tenant_id', $location->tenant_id)
                    ->where('location_id', $location->id)
                    ->exists();

                if ($exists) {
                    $counts['existing_plans_skipped']++;

                    continue;
                }

                if (! $this->option('dry-run')) {
                    LocationGrowthPlan::query()->create([
                        'tenant_id' => $location->tenant_id,
                        'location_id' => $location->id,
                        'planned_services' => [],
                        'planned_products' => [],
                        'planned_offers' => [],
                        'planned_events' => [],
                    ]);
                }

                $counts['plans_created']++;
            }
        });

        $this->line(json_encode($counts, JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }

    private function locations(): Builder
    {
        return Location::query()
            ->when(! $this->option('all-tenants'), fn (Builder $query): Builder => $query->where('tenant_id', (int) $this->option('tenant-id')))
            ->when(filled($this->option('location-id')), fn (Builder $query): Builder => $query->whereKey((int) $this->option('location-id')))
            ->orderBy('id');
    }
}
