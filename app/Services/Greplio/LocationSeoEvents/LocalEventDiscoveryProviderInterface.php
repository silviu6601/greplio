<?php

namespace App\Services\Greplio\LocationSeoEvents;

use App\Models\Location;

interface LocalEventDiscoveryProviderInterface
{
    /**
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    public function discover(Location $location, array $options = []): array;
}
