<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Services\Greplio\LocationSeoEventOpportunityService;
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

    public function handle(LocationSeoEventOpportunityService $service): int
    {
        if (! ((bool) $this->option('all-tenants') || filled($this->option('tenant-id')))) {
            $this->error('Provide --tenant-id or --all-tenants.');

            return self::FAILURE;
        }

        $counts = [
            'locations_checked' => 0,
            'events_discovered' => 0,
            'seasonal_opportunities' => 0,
            'local_events_discovered' => 0,
            'seasonal_opportunities_created' => 0,
            'seasonal_duplicates_skipped' => 0,
            'local_event_search_skipped_or_failed' => 0,
            'local_event_search_pending' => 0,
            'provider_pending' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];

        $this->locations()->chunkById(50, function ($locations) use (&$counts, $service): void {
            foreach ($locations as $location) {
                $counts['locations_checked']++;

                try {
                    $result = $service->discoverForLocation($location, [
                        'lookahead_days' => (int) ($this->option('lookahead-days') ?: config('services.greplio.location_seo_event_lookahead_days', 45)),
                        'dry_run' => (bool) $this->option('dry-run'),
                    ]);
                    $counts['events_discovered'] += $result['events_discovered'];
                    $counts['seasonal_opportunities'] += $result['seasonal_opportunities'];
                    $counts['local_events_discovered'] += $result['local_events_discovered'];
                    $counts['seasonal_opportunities_created'] += $result['seasonal_opportunities_created'];
                    $counts['seasonal_duplicates_skipped'] += $result['seasonal_duplicates_skipped'];
                    $counts['local_event_search_skipped_or_failed'] += $result['local_event_search_skipped_or_failed'];
                    $counts['local_event_search_pending'] += (bool) $result['provider_pending'] ? 1 : 0;
                    $counts['provider_pending'] += (bool) $result['provider_pending'] ? 1 : 0;
                    $counts['skipped'] += $result['skipped'];
                } catch (\Throwable) {
                    $counts['errors']++;
                }
            }
        });

        $this->line(json_encode($counts, JSON_PRETTY_PRINT));

        if ($counts['provider_pending'] > 0) {
            $this->line('DataForSEO task pending; generated fallback seasonal/baseline suggestions from available data.');
        }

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
