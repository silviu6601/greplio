<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\DiscoverLocationSeoEventsJob;
use App\Models\Location;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class GreplioDiscoverLocationSeoEventsCommand extends Command
{
    protected $signature = 'greplio:discover-location-seo-events
        {--tenant-id= : Tenant id}
        {--location-id= : Location id}
        {--all-tenants : Process all tenants}
        {--lookahead-days= : Days to look ahead}
        {--force : Reserved for forced refresh}
        {--dry-run : Count only without writes}';

    protected $description = 'Discover safe local and seasonal SEO event opportunities.';

    public function handle(): int
    {
        if (! ((bool) $this->option('all-tenants') || filled($this->option('tenant-id')))) {
            $this->error('Provide --tenant-id or --all-tenants.');

            return self::FAILURE;
        }

        $counts = [
            'locations_checked' => 0,
            'jobs_dispatched' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];

        $this->locations()->chunkById(50, function ($locations) use (&$counts): void {
            foreach ($locations as $location) {
                $counts['locations_checked']++;

                if ((bool) $this->option('dry-run')) {
                    continue;
                }

                DiscoverLocationSeoEventsJob::dispatch(
                    (int) $location->tenant_id,
                    (int) $location->id,
                    [
                        'lookahead_days' => (int) ($this->option('lookahead-days') ?: config('services.greplio.location_seo_event_lookahead_days', 45)),
                        'force' => (bool) $this->option('force'),
                        'trigger' => 'scheduled_location_seo_events',
                    ],
                )->onQueue('seo');

                $counts['jobs_dispatched']++;
            }
        });

        $this->line(json_encode($counts, JSON_PRETTY_PRINT));

        return $counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function locations(): Builder
    {
        return Location::query()
            ->when(! $this->option('all-tenants'), fn (Builder $query): Builder => $query->where('tenant_id', (int) $this->option('tenant-id')))
            ->when(filled($this->option('location-id')), fn (Builder $query): Builder => $query->whereKey((int) $this->option('location-id')))
            ->orderBy('id');
    }
}
