<?php

namespace App\Services\Greplio;

use App\Constants\LocationConnectionState;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\ReviewProviderMapping;
use App\Models\SocialConnection;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Support\Greplio\BundleSocialIdentifiers;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LocationConnectionHealthService
{
    /**
     * @return array<string, mixed>
     */
    public function forLocation(Location $location): array
    {
        return $this->forLocations(collect([$location]))->first();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function forLocations(Collection $locations): Collection
    {
        $locationIds = $locations->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $readIdentities = ExternalLocationIdentity::query()
            ->whereIn('location_id', $locationIds)
            ->where('provider_slug', 'google')
            ->get()
            ->groupBy('location_id');

        $workspaces = SocialWorkspace::query()
            ->whereIn('location_id', $locationIds)
            ->where('provider_slug', SocialProvider::BUNDLE_SOCIAL)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->get()
            ->keyBy('location_id');

        $workspaceIds = $workspaces->pluck('id')->all();
        $connections = SocialConnection::query()
            ->whereIn('social_workspace_id', $workspaceIds)
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->get()
            ->keyBy('social_workspace_id');

        $bindings = LocationSocialDestination::query()
            ->whereIn('location_id', $locationIds)
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->get()
            ->keyBy('location_id');

        $eligibleReviewMappings = ReviewProviderMapping::query()
            ->whereIn('location_id', $locationIds)
            ->where('provider', 'bundlesocial')
            ->where('status', 'eligible')
            ->where('verification_method', 'EXACT')
            ->whereNotNull('verified_at')
            ->selectRaw('location_id, COUNT(*) as count')
            ->groupBy('location_id')
            ->pluck('count', 'location_id');

        return $locations->map(function (Location $location) use (
            $readIdentities,
            $workspaces,
            $connections,
            $bindings,
            $eligibleReviewMappings,
        ): array {
            return $this->buildState(
                $location,
                $readIdentities->get($location->id)?->sortByDesc('last_verified_at')->first(),
                $workspaces->get($location->id),
                $connections->get($workspaces->get($location->id)?->id),
                $bindings->get($location->id),
                $eligibleReviewMappings->get($location->id, 0),
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function forTenant(Tenant $tenant): array
    {
        $locations = $tenant->locations()
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();

        $rows = $this->forLocations($locations);

        return [
            'locations' => $rows->count(),
            'rows' => $rows->values()->all(),
            'connected' => $rows->where('state', LocationConnectionState::CONNECTED)->count(),
            'read_only' => $rows->where('state', LocationConnectionState::READ_ONLY)->count(),
            'needs_google_connection' => $rows->where('state', LocationConnectionState::NEEDS_GOOGLE_CONNECTION)->count(),
            'needs_location_mapping' => $rows->where('state', LocationConnectionState::NEEDS_LOCATION_MAPPING)->count(),
            'needs_reconnect' => $rows->where('state', LocationConnectionState::NEEDS_RECONNECT)->count(),
            'needs_attention' => $rows->where('state', LocationConnectionState::NEEDS_ATTENTION)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildState(
        Location $location,
        ?ExternalLocationIdentity $readIdentity,
        ?SocialWorkspace $workspace,
        ?SocialConnection $connection,
        ?LocationSocialDestination $binding,
        int $eligibleReviewMappings,
    ): array {
        $readReady = $this->readIdentityHealthy($readIdentity);
        $initialSyncRunning = false;
        $googleConnected = $this->connectionHealthy($workspace, $connection);
        $reconnectRequired = $this->connectionReconnectRequired($connection);
        $destinationVerified = $this->bindingVerified($binding, $connection);
        $destinationMapped = $binding !== null && $binding->status !== LocationSocialDestinationStatus::ARCHIVED;

        $postingReady = $readReady
            && $googleConnected
            && $destinationVerified
            && $workspace !== null
            && $connection !== null
            && $binding !== null
            && $workspace->status === SocialWorkspaceStatus::ACTIVE
            && $connection->selected_channel_id === $binding->provider_channel_id;

        $reviewReplyReady = $postingReady;

        $state = match (true) {
            $reconnectRequired => LocationConnectionState::NEEDS_RECONNECT,
            ! $readReady => LocationConnectionState::NEEDS_GOOGLE_CONNECTION,
            ! $googleConnected => LocationConnectionState::READ_ONLY,
            ! $destinationMapped, ! $destinationVerified => LocationConnectionState::NEEDS_LOCATION_MAPPING,
            ! $postingReady => LocationConnectionState::NEEDS_ATTENTION,
            default => LocationConnectionState::CONNECTED,
        };

        return [
            'location_id' => $location->id,
            'location' => $location,
            'state' => $state,
            'read_ready' => $readReady,
            'initial_sync_running' => $initialSyncRunning,
            'google_connected' => $googleConnected,
            'reconnect_required' => $reconnectRequired,
            'destination_mapped' => $destinationMapped,
            'destination_verified' => $destinationVerified,
            'posting_ready' => $postingReady,
            'review_reply_ready' => $reviewReplyReady,
            'review_reply_reason' => $reviewReplyReady ? 'bundle_google_business_connected' : 'bundle_google_business_not_connected',
            'read_state' => $this->readState($readReady, $initialSyncRunning),
            'google_state' => $this->googleState($googleConnected, $reconnectRequired, $destinationMapped),
            'posting_state' => $postingReady ? 'ready' : 'not_ready',
            'replies_state' => 'not_ready',
        ];
    }

    private function readIdentityHealthy(?ExternalLocationIdentity $identity): bool
    {
        if ($identity === null) {
            return false;
        }

        return $this->hasRealGoogleIdentifier($identity);
    }

    private function connectionHealthy(?SocialWorkspace $workspace, ?SocialConnection $connection): bool
    {
        if ($workspace === null || $workspace->status !== SocialWorkspaceStatus::ACTIVE) {
            return false;
        }

        if (BundleSocialIdentifiers::looksLikeFakeTeamId($workspace->external_team_id)) {
            return false;
        }

        if ($connection === null || blank($connection->external_social_account_id)) {
            return false;
        }

        if (BundleSocialIdentifiers::looksLikeFakeAccountId($connection->external_social_account_id)) {
            return false;
        }

        return ! in_array($connection->status, [
            SocialConnectionStatus::NOT_CONNECTED,
            SocialConnectionStatus::DISCONNECTED,
            SocialConnectionStatus::NEEDS_ATTENTION,
        ], true);
    }

    private function connectionReconnectRequired(?SocialConnection $connection): bool
    {
        return $connection !== null && in_array($connection->status, [
            SocialConnectionStatus::DISCONNECTED,
            SocialConnectionStatus::NEEDS_ATTENTION,
        ], true);
    }

    private function bindingVerified(?LocationSocialDestination $binding, ?SocialConnection $connection): bool
    {
        if ($binding === null || $connection === null) {
            return false;
        }

        if (BundleSocialIdentifiers::looksLikeFakeChannelId($binding->provider_channel_id)
            || BundleSocialIdentifiers::looksLikeFakeChannelId($connection->selected_channel_id)) {
            return false;
        }

        return $binding->status === LocationSocialDestinationStatus::VERIFIED
            && $binding->verified_at !== null;
    }

    private function hasRealGoogleIdentifier(ExternalLocationIdentity $identity): bool
    {
        if (filled($identity->cid) && preg_match('/^[1-9][0-9]{9,24}$/', (string) $identity->cid) === 1) {
            return true;
        }

        if (! filled($identity->place_id)) {
            return false;
        }

        $placeId = (string) $identity->place_id;

        return strlen($placeId) >= 16
            && ! str_contains($placeId, ' ')
            && ! Str::of($placeId)->lower()->contains(['demo', 'fake', 'test', 'example', 'greplio'])
            && Str::startsWith($placeId, 'ChIJ');
    }

    private function readState(bool $readReady, bool $initialSyncRunning): string
    {
        if ($initialSyncRunning) {
            return 'syncing';
        }

        return $readReady ? 'ready' : 'setup_required';
    }

    private function googleState(bool $googleConnected, bool $reconnectRequired, bool $destinationMapped): string
    {
        if ($reconnectRequired) {
            return 'reconnect_required';
        }

        if (! $googleConnected) {
            return 'setup_required';
        }

        return $destinationMapped ? 'connected' : 'choose_profile';
    }
}
