<?php

namespace App\Services\Greplio\BusinessProfileProviders\Contracts;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;

interface BusinessProfileProviderInterface
{
    public function providerSlug(): string;

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function fetchProfile(Location $location, ?ExternalLocationIdentity $identity = null, array $options = []): array;
}
