<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\ProfileSnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Introduces a controlled provider-side change on the isolated R2 simulation
 * so the stale-proposal recovery workflow can be exercised in a browser. It
 * writes a fresh snapshot only; it never touches actions, decisions or live
 * provider records.
 */
class SimulateR2ProviderChange extends Command
{
    protected $signature = 'r2:simulate-provider-change
        {--location=75 : Location id of the isolated QA profile}
        {--services= : Comma-separated service display names for the new snapshot}';

    protected $description = 'Apply a controlled provider-side service change to the R2 simulation';

    public function handle(): int
    {
        $location = Location::query()->findOrFail((int) $this->option('location'));

        if (! in_array(app()->environment(), ['local', 'dev', 'development', 'test', 'testing'], true)
            && config('profile_audit.development_tier', 'production') !== 'development') {
            $this->error('Refusing to change a profile outside a development deployment.');

            return self::FAILURE;
        }

        $prefix = (string) config('greplio.qa.simulated_team_prefix', 'simulated-team-');
        if (! str_starts_with((string) $location->bundle_team_id, $prefix)) {
            $this->error("Refusing to change a location that is not an isolated QA simulation: {$location->name}");

            return self::FAILURE;
        }

        $services = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) $this->option('services')),
        )));

        if ($services === []) {
            $this->error('Provide --services as a comma-separated list.');

            return self::FAILURE;
        }

        $snapshot = ProfileSnapshot::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => $location->name,
                'primary_category' => ['name' => 'categories/gcid:hvac_contractor', 'displayName' => 'HVAC contractor'],
                'address' => ['regionCode' => 'US'],
                'service_items' => array_map(
                    fn (string $name): array => ['freeFormServiceItem' => ['category' => 'categories/gcid:hvac_contractor', 'label' => ['displayName' => $name]]],
                    $services,
                ),
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'content_hash' => hash('sha256', json_encode($services, JSON_THROW_ON_ERROR)),
            'captured_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $this->info(json_encode([
            'location' => $location->name,
            'snapshot_id' => $snapshot->getKey(),
            'services' => $services,
            'classification' => 'SIMULATED CONNECTED PROFILE',
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
