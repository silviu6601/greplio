<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\SyncLocationSeoDataJob;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class GreplioSyncLocationSeoDataCommand extends Command
{
    protected $signature = 'greplio:sync-location-seo-data
        {--tenant-id= : Tenant id}
        {--location-id= : Location id}
        {--all-tenants : Process all tenants}
        {--force : Reserved for forced refresh}
        {--dry-run : Count only without writes}';

    protected $description = 'Sync safe location SEO data from public Business Profile sources.';

    public function handle(): int
    {
        if (! $this->hasValidScope()) {
            $this->error('Provide --tenant-id or --all-tenants.');

            return self::FAILURE;
        }

        $counts = ['locations_checked' => 0, 'jobs_dispatched' => 0, 'skipped' => 0, 'errors' => 0];

        $this->locations()->chunkById(50, function ($locations) use (&$counts): void {
            foreach ($locations as $location) {
                $counts['locations_checked']++;

                if ((bool) $this->option('dry-run')) {
                    continue;
                }

                SyncLocationSeoDataJob::dispatch(
                    (int) $location->tenant_id,
                    (int) $location->id,
                    [
                        'force' => (bool) $this->option('force'),
                        'trigger' => 'scheduled_location_seo_snapshot',
                    ],
                )->onQueue('seo');

                $counts['jobs_dispatched']++;
            }
        });

        $this->line(json_encode($counts, JSON_PRETTY_PRINT));

        return $counts['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function hasValidScope(): bool
    {
        return (bool) $this->option('all-tenants') || filled($this->option('tenant-id'));
    }

    private function locations(): Builder
    {
        return Location::query()
            ->when(! $this->option('all-tenants'), fn (Builder $query): Builder => $query->where('tenant_id', (int) $this->option('tenant-id')))
            ->when(filled($this->option('location-id')), fn (Builder $query): Builder => $query->whereKey((int) $this->option('location-id')))
            ->whereIn('tenant_id', Tenant::query()->pluck('id'))
            ->orderBy('id');
    }
}
