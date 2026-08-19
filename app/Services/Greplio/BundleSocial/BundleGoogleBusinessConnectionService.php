<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Support\Greplio\BundleSocialIdentifiers;

class BundleGoogleBusinessConnectionService
{
    public function __construct(
        private readonly SocialConnectionService $connectionService,
    ) {}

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
            || BundleSocialIdentifiers::looksLikeFakeTeamId($workspace->external_team_id)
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
            || BundleSocialIdentifiers::looksLikeFakeAccountId($connection->external_social_account_id)
            || blank($connection->selected_channel_id)
            || BundleSocialIdentifiers::looksLikeFakeChannelId($connection->selected_channel_id)
            || BundleSocialIdentifiers::looksLikeFakeChannelId($binding->provider_channel_id)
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

    /**
     * @return array{connected: bool, team_id: ?string, account_id: ?string, channel_id: ?string, reason: ?string}
     */
    public function reconcile(Location $location): array
    {
        $workspace = SocialWorkspace::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider_slug', SocialProvider::BUNDLE_SOCIAL)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->first();

        if ($workspace === null || blank($workspace->external_team_id)) {
            return $this->notConnected('No primary Bundle workspace exists for this location.');
        }

        try {
            $this->connectionService->reconcileWorkspace($workspace);
        } catch (BundleSocialClientException $exception) {
            return $this->notConnected($exception->getMessage());
        }

        $connection = SocialConnection::query()
            ->where('social_workspace_id', $workspace->id)
            ->where('provider', 'GOOGLE_BUSINESS')
            ->where('status', SocialConnectionStatus::CONNECTED)
            ->first();

        if ($connection === null || blank($connection->selected_channel_id)) {
            return $this->notConnected('Bundle reconciliation did not find a connected Google Business account.');
        }

        $existing = LocationSocialDestination::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', 'GOOGLE_BUSINESS')
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->where('provider_channel_id', $connection->selected_channel_id)
            ->first();

        if ($existing !== null && $existing->status === LocationSocialDestinationStatus::VERIFIED) {
            return $this->forLocation($location);
        }

        $destination = SocialDestination::query()
            ->where('social_connection_id', $connection->id)
            ->where('external_channel_id', $connection->selected_channel_id)
            ->first();

        if ($destination === null) {
            $sameNameDestinations = SocialDestination::query()
                ->where('social_connection_id', $connection->id)
                ->where('name', $location->name)
                ->get();

            if ($sameNameDestinations->count() !== 1) {
                return $this->notConnected('Could not uniquely match the connected Google Business Profile to this location.');
            }

            $destination = $sameNameDestinations->first();
        }

        try {
            $binding = $this->connectionService->mapDestination($destination, $location);
            $this->connectionService->verifyBinding($binding);
        } catch (SocialRoutingException $exception) {
            return $this->notConnected($exception->getMessage());
        }

        return $this->forLocation($location);
    }
}
