<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;

class LocationSocialDestinationResolver
{
    public function __construct(
        private readonly GoogleBusinessBindingIntegrityService $bindingIntegrity,
    ) {}

    public function resolvePrimaryDestination(Location $location, string $platform): ResolvedSocialDestination
    {
        if ($platform !== SocialPlatform::GOOGLE_BUSINESS) {
            throw new SocialRoutingException('Only Google Business destinations are supported.');
        }

        $binding = LocationSocialDestination::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', $platform)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->where('status', LocationSocialDestinationStatus::VERIFIED)
            ->first();

        if ($binding === null) {
            throw new SocialRoutingException('No verified primary social destination is configured.');
        }

        $workspace = SocialWorkspace::query()->find($binding->social_workspace_id);
        $connection = SocialConnection::query()->find($binding->social_connection_id);
        $destination = SocialDestination::query()->find($binding->social_destination_id);

        if ($workspace === null || $connection === null || $destination === null) {
            throw new SocialRoutingException('Social destination routing references are incomplete.');
        }

        if ($workspace->tenant_id !== $location->tenant_id
            || $workspace->location_id !== $location->id
            || $workspace->role !== SocialWorkspaceRole::PRIMARY
            || $workspace->status !== SocialWorkspaceStatus::ACTIVE
            || $workspace->external_team_id === null) {
            throw new SocialRoutingException('Social workspace routing invariant failed.');
        }

        if ($connection->status !== SocialConnectionStatus::CONNECTED
            || $connection->provider !== $platform
            || $connection->selected_channel_id !== $binding->provider_channel_id
            || $connection->external_social_account_id === null) {
            throw new SocialRoutingException('Provider connection is not healthy for the selected destination.');
        }

        // Fail closed: the exact Google profile may only be actively verified
        // for ONE Greplio location. Never pick an arbitrary winner.
        $this->bindingIntegrity->assertChannelNotVerifiedElsewhere(
            (string) $binding->provider_channel_id,
            $location,
            $binding->id,
        );

        return new ResolvedSocialDestination(
            $location,
            $workspace,
            $connection,
            $destination,
            $binding,
        );
    }
}
