<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialWorkspace;

class BundleGoogleBusinessConnectionService
{
    /**
     * @return array{connected: bool, team_id: ?string, account_id: ?string, channel_id: ?string, reason: ?string}
     */
    public function forLocation(Location $location): array
    {
        $binding = LocationSocialDestination::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', 'GOOGLE_BUSINESS')
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->where('status', LocationSocialDestinationStatus::VERIFIED)
            ->whereNotNull('verified_at')
            ->first();

        if ($binding === null) {
            return $this->notConnected('No verified primary Google Business destination is configured for this location.');
        }

        $workspace = SocialWorkspace::query()->find($binding->social_workspace_id);

        if ($workspace === null
            || $workspace->tenant_id !== $location->tenant_id
            || $workspace->location_id !== $location->id
            || $workspace->role !== SocialWorkspaceRole::PRIMARY
            || $workspace->status !== SocialWorkspaceStatus::ACTIVE
            || blank($workspace->external_team_id)) {
            return $this->notConnected('The location social workspace is not active or does not have a Bundle team id.');
        }

        $connection = SocialConnection::query()->find($binding->social_connection_id);

        if ($connection === null
            || $connection->tenant_id !== $location->tenant_id
            || $connection->social_workspace_id !== $workspace->id
            || $connection->provider !== 'GOOGLE_BUSINESS'
            || $connection->status !== SocialConnectionStatus::CONNECTED
            || blank($connection->external_social_account_id)
            || blank($connection->selected_channel_id)
            || $connection->selected_channel_id !== $binding->provider_channel_id) {
            return $this->notConnected('The connected Google Business account or channel is not healthy for this location.');
        }

        return [
            'connected' => true,
            'team_id' => (string) $workspace->external_team_id,
            'account_id' => (string) $connection->external_social_account_id,
            'channel_id' => (string) $connection->selected_channel_id,
            'reason' => null,
        ];
    }

    /**
     * @return array{connected: bool, team_id: ?string, account_id: ?string, channel_id: ?string, reason: ?string}
     */
    private function notConnected(string $reason): array
    {
        return [
            'connected' => false,
            'team_id' => null,
            'account_id' => null,
            'channel_id' => null,
            'reason' => $reason,
        ];
    }
}
