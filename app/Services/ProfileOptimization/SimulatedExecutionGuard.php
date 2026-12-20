<?php

namespace App\Services\ProfileOptimization;

use App\Models\Location;

/**
 * Central guard for isolated simulated connected-profile records.
 *
 * A simulation may only run on a trusted development deployment and against
 * an explicitly allowlisted QA tenant/location whose provider identity carries
 * the reserved simulated-team prefix. A genuine customer record can never
 * satisfy all three checks, so reset, provider-change and simulated-execution
 * entry points share one source of truth instead of repeating weaker checks.
 */
class SimulatedExecutionGuard
{
    public function isDevelopmentDeployment(): bool
    {
        return in_array(app()->environment(), ['local', 'dev', 'development', 'test', 'testing'], true)
            || config('profile_audit.development_tier', 'production') === 'development';
    }

    public function isIsolatedSimulation(Location $location): bool
    {
        $prefix = trim((string) config('greplio.qa.simulated_team_prefix', 'simulated-team-'));
        $allowlist = array_map('intval', (array) config('greplio.qa.simulated_location_ids', []));

        return $prefix !== ''
            && str_starts_with((string) $location->bundle_team_id, $prefix)
            && str_contains((string) $location->name, 'simulated')
            && in_array((int) $location->getKey(), $allowlist, true);
    }
}
