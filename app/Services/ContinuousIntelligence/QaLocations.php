<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\ProfileOptimization\SimulatedExecutionGuard;

/** Isolated QA records that may run the schedule without a connection. Always empty outside development. */
class QaLocations
{
    public function __construct(private readonly SimulatedExecutionGuard $guard) {}

    /** @return array<int, int> */
    public function ids(): array
    {
        if (! $this->guard->isDevelopmentDeployment()) {
            return [];
        }

        return array_values(array_filter(array_map(intval(...), explode(',', (string) config('continuous_intelligence.qa.location_ids')))));
    }

    public function includes(int $locationId): bool
    {
        return in_array($locationId, $this->ids(), true);
    }

    public function simulated(int $locationId): bool
    {
        return (bool) config('continuous_intelligence.qa.simulated') && $this->includes($locationId);
    }
}
