<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Models\SocialWorkspace;

class BundleSocialPortalService
{
    public function __construct(
        private readonly BundleSocialWorkspaceResolver $workspaceResolver,
        private readonly SocialConnectionService $connectionService,
    ) {}

    public function createForLocation(Location $location, string $returnUrl): string
    {
        return $this->createForWorkspace(
            $this->workspaceResolver->forLocation($location),
            $returnUrl,
        );
    }

    public function createForWorkspace(SocialWorkspace $workspace, string $returnUrl): string
    {
        return $this->connectionService->createPortalLink(
            $workspace,
            SocialPlatform::GOOGLE_BUSINESS,
            $returnUrl,
        );
    }
}
