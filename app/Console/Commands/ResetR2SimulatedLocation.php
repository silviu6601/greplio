<?php

namespace App\Console\Commands;

use App\Models\BusinessAction;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Services\BusinessManager\ServiceIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Resets the isolated R2 browser-QA location to a deterministic
 * "ready to prepare" state. It never touches real customer records and is
 * safe to run repeatedly while historical evidence stays in Git.
 */
class ResetR2SimulatedLocation extends Command
{
    protected $signature = 'r2:reset-simulated
        {--location=75 : Location id of the isolated QA profile}';

    protected $description = 'Reset the isolated R2 simulated connected location for browser QA';

    public function handle(): int
    {
        $location = Location::query()->findOrFail((int) $this->option('location'));

        if (! $this->isDevelopmentDeployment()) {
            $this->error('Refusing to reset a location outside a development deployment.');

            return self::FAILURE;
        }

        if (! $this->isIsolatedSimulation($location)) {
            $this->error("Refusing to reset a location that is not an isolated QA simulation: {$location->name}");

            return self::FAILURE;
        }

        $removed = BusinessAction::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->delete();

        $superseded = 0;
        $seen = [];
        $rows = GrowthOpportunity::query()
            ->where('location_id', $location->getKey())
            ->where('tenant_id', $location->tenant_id)
            ->whereNull('superseded_at')
            ->orderByDesc('generated_at')
            ->get();

        foreach ($rows as $row) {
            if (! filled($row->offering)) {
                continue;
            }

            $key = $row->type.'|'.ServiceIdentity::canonical((string) $row->offering);

            if (isset($seen[$key])) {
                $row->forceFill(['superseded_at' => now()])->save();
                $superseded += 1;
            } else {
                $seen[$key] = true;
            }
        }

        $latest = $location->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->whereIn('status', ['completed', 'partial'])
            ->latest('captured_at')
            ->first();

        $createdSnapshot = false;
        if ($latest === null || ! $this->snapshotMatchesBaseline($latest)) {
            $latest = $this->createBaselineSnapshot($location);
            $createdSnapshot = true;
        }

        $this->info(json_encode([
            'location' => $location->name,
            'removed_actions' => $removed,
            'superseded_duplicates' => $superseded,
            'active_opportunities' => $this->activeOpportunityCount($location),
            'snapshot_id' => $latest?->getKey(),
            'snapshot_recreated' => $createdSnapshot,
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }

    private function activeOpportunityCount(Location $location): int
    {
        return GrowthOpportunity::query()
            ->where('location_id', $location->getKey())
            ->whereNull('superseded_at')
            ->where('lifecycle_state', 'confirmed')
            ->count();
    }

    private function snapshotMatchesBaseline(ProfileSnapshot $snapshot): bool
    {
        $names = collect((array) data_get($snapshot->normalized, 'service_items', []))
            ->map(fn (mixed $item): string => (string) data_get($item, 'freeFormServiceItem.label.displayName'))
            ->sort()
            ->values()
            ->all();

        return $names === ['Drain Cleaning', 'Emergency Plumbing'];
    }

    private function createBaselineSnapshot(Location $location): ProfileSnapshot
    {
        return ProfileSnapshot::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => $location->name,
                'primary_category' => ['name' => 'categories/gcid:hvac_contractor', 'displayName' => 'HVAC contractor'],
                'address' => ['regionCode' => 'US'],
                'service_items' => [
                    ['freeFormServiceItem' => ['category' => 'categories/gcid:hvac_contractor', 'label' => ['displayName' => 'Drain Cleaning']]],
                    ['freeFormServiceItem' => ['category' => 'categories/gcid:hvac_contractor', 'label' => ['displayName' => 'Emergency Plumbing']]],
                ],
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'content_hash' => hash('sha256', json_encode(['Drain Cleaning', 'Emergency Plumbing'], JSON_THROW_ON_ERROR)),
            'captured_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
    }

    private function isDevelopmentDeployment(): bool
    {
        return in_array(app()->environment(), ['local', 'dev', 'development', 'test', 'testing'], true)
            || config('profile_audit.development_tier', 'production') === 'development';
    }

    private function isIsolatedSimulation(Location $location): bool
    {
        $prefix = (string) config('greplio.qa.simulated_team_prefix', 'simulated-team-');

        return str_starts_with((string) $location->bundle_team_id, $prefix)
            && str_contains((string) $location->name, 'simulated');
    }
}
