<?php

namespace App\Services\Greplio\BundleSocial;

use App\Models\Location;
use App\Models\SocialWorkspace;

class BundleSocialWorkspaceResolver
{
    public function __construct(
        private readonly SocialWorkspaceService $workspaceService,
    ) {}

    public function forLocation(Location $location): SocialWorkspace
    {
        return $this->workspaceService->ensurePrimaryWorkspace($location);
    }
}
