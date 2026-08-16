<?php

namespace App\Services\Greplio\BundleSocial;

use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;

class ResolvedSocialDestination
{
    public function __construct(
        public readonly Location $location,
        public readonly SocialWorkspace $workspace,
        public readonly SocialConnection $connection,
        public readonly SocialDestination $destination,
        public readonly LocationSocialDestination $binding,
    ) {}

    public function channelId(): string
    {
        return $this->binding->provider_channel_id;
    }
}
