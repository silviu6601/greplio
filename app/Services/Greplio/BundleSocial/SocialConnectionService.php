<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialProviderIdentity;
use App\Models\SocialWorkspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SocialConnectionService
{
    public function __construct(
        private readonly BundleSocialClientInterface $client,
        private readonly SocialWorkspaceService $workspaceService,
        private readonly SocialAuditLogger $auditLogger,
        private readonly GoogleBusinessBindingIntegrityService $bindingIntegrity,
    ) {}

    public function createPortalLink(SocialWorkspace $workspace, string $platform, string $returnUrl): string
    {
        $team = $this->client->getTeam($workspace->external_team_id);
        $portal = $this->client->createPortalLink([
            'teamId' => $team['id'],
            'socialAccountTypes' => [$platform],
            'redirectUrl' => $returnUrl,
            'expiresIn' => 30,
            'hidePoweredBy' => true,
        ]);

        $this->auditLogger->record(
            $workspace->tenant,
            'social.portal.created',
            auth()->user(),
            $workspace,
            [
                'platform' => $platform,
                'team_id' => $team['id'],
            ],
        );

        return $portal['url'];
    }

    public function copyConnection(SocialConnection $source, SocialWorkspace $targetWorkspace, bool $resetChannel = false): array
    {
        $sourceWorkspace = $this->workspaceForConnection($source);
        $copied = $this->client->copySocialAccounts([
            'fromTeamId' => $sourceWorkspace->external_team_id,
            'toTeamId' => $targetWorkspace->external_team_id,
            'socialAccountTypes' => [$source->provider],
            'resetChannel' => $resetChannel,
        ]);

        $this->reconcileWorkspace($targetWorkspace);
        $this->auditLogger->record(
            $targetWorkspace->tenant,
            'social.copy.completed',
            auth()->user(),
            $targetWorkspace,
            [
                'source_team_id' => $sourceWorkspace->external_team_id,
                'target_team_id' => $targetWorkspace->external_team_id,
                'platform' => $source->provider,
                'reset_channel' => $resetChannel,
            ],
        );

        return $copied;
    }

    public function setChannel(SocialConnection $connection, string $channelId): SocialConnection
    {
        $workspace = $this->workspaceForConnection($connection);
        $account = $this->client->setChannel([
            'type' => $connection->provider,
            'teamId' => $workspace->external_team_id,
            'channelId' => $channelId,
        ]);

        $connection->update([
            'selected_channel_id' => $account['selectedChannelId'] ?? $channelId,
            'status' => SocialConnectionStatus::CONNECTED,
            'last_error' => null,
            'metadata' => array_merge($connection->metadata ?? [], [
                'account' => $account,
            ]),
        ]);

        $this->reconcileWorkspace($workspace);

        return $connection->refresh();
    }

    public function unsetChannel(SocialConnection $connection): SocialConnection
    {
        $workspace = $this->workspaceForConnection($connection);
        $account = $this->client->unsetChannel([
            'type' => $connection->provider,
            'teamId' => $workspace->external_team_id,
        ]);

        $connection->update([
            'selected_channel_id' => null,
            'status' => SocialConnectionStatus::AUTHENTICATED_NO_CHANNEL,
            'metadata' => array_merge($connection->metadata ?? [], [
                'account' => $account,
            ]),
        ]);

        return $connection->refresh();
    }

    public function disconnect(SocialConnection $connection): SocialConnection
    {
        $workspace = $this->workspaceForConnection($connection);

        $this->assertWorkspaceMutationScopeIsExact($workspace);

        $this->withWorkspaceLock($workspace, function () use ($connection, $workspace): void {
            $this->client->disconnect([
                'type' => $connection->provider,
                'teamId' => $workspace->external_team_id,
            ]);
        });

        $connection->update([
            'status' => SocialConnectionStatus::DISCONNECTED,
            'selected_channel_id' => null,
            'last_reconciled_at' => now(),
        ]);

        LocationSocialDestination::query()
            ->where('social_connection_id', $connection->id)
            ->update(['status' => LocationSocialDestinationStatus::ARCHIVED]);

        $this->auditLogger->record(
            $connection->tenant,
            'social.disconnect.completed',
            auth()->user(),
            $connection,
            [
                'workspace_id' => $connection->social_workspace_id,
                'platform' => $connection->provider,
            ],
        );

        return $connection->refresh();
    }

    public function changeDestination(SocialDestination $destination, Location $location): LocationSocialDestination
    {
        if ($destination->tenant_id !== $location->tenant_id) {
            throw new SocialRoutingException('Provider destination and location belong to different tenants.');
        }

        $connection = SocialConnection::query()->findOrFail($destination->social_connection_id);
        $workspace = $this->workspaceForConnection($connection);

        return $this->withWorkspaceLock($workspace, function () use ($connection, $workspace, $destination, $location): LocationSocialDestination {
            $selectedChannelId = $connection->selected_channel_id;

            if ($selectedChannelId !== $destination->external_channel_id) {
                if (filled($selectedChannelId)) {
                    $this->unsetChannel($connection);
                }

                $this->setChannel($connection, $destination->external_channel_id);
                $connection = $connection->refresh();
            }

            $this->reconcileWorkspace($workspace);

            return DB::transaction(function () use ($connection, $destination, $location): LocationSocialDestination {
                $existing = LocationSocialDestination::query()
                    ->where('location_id', $location->id)
                    ->where('provider', $destination->provider)
                    ->where('role', SocialWorkspaceRole::PRIMARY)
                    ->where('status', '!=', LocationSocialDestinationStatus::ARCHIVED)
                    ->lockForUpdate()
                    ->first();

                // The exact Google profile may not be actively mapped/verified
                // for another Greplio location while we change this one.
                $this->bindingIntegrity->assertChannelBindable(
                    (string) $destination->external_channel_id,
                    $location,
                    $existing?->id,
                );

                if ($existing !== null && $existing->social_connection_id !== $connection->id) {
                    throw new SocialRoutingException('Alternate provider identity for this destination requires explicit verification before promotion.');
                }

                if ($existing !== null && $existing->provider_channel_id === $destination->external_channel_id) {
                    return $this->verifyBinding($existing);
                }

                if ($existing !== null) {
                    $existing->update([
                        'social_destination_id' => $destination->id,
                        'provider_channel_id' => $destination->external_channel_id,
                        'status' => LocationSocialDestinationStatus::MAPPED,
                        'verified_at' => null,
                        'metadata' => array_merge($existing->metadata ?? [], [
                            'source' => 'explicit_change_profile',
                            'previous_provider_channel_id' => $existing->provider_channel_id,
                        ]),
                    ]);

                    $this->auditLogger->record(
                        $location->tenant,
                        'social.destination.changed',
                        auth()->user(),
                        $existing,
                        [
                            'location_id' => $location->id,
                            'previous_provider_channel_id' => $existing->getOriginal('provider_channel_id'),
                            'new_provider_channel_id' => $destination->external_channel_id,
                        ],
                    );

                    return $this->verifyBinding($existing->refresh());
                }

                $binding = LocationSocialDestination::query()->create([
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'social_workspace_id' => $connection->social_workspace_id,
                    'social_connection_id' => $connection->id,
                    'social_destination_id' => $destination->id,
                    'provider' => $destination->provider,
                    'provider_channel_id' => $destination->external_channel_id,
                    'role' => SocialWorkspaceRole::PRIMARY,
                    'status' => LocationSocialDestinationStatus::MAPPED,
                    'verified_at' => null,
                    'metadata' => [
                        'source' => 'explicit_change_profile',
                        'previous_provider_channel_id' => null,
                    ],
                ]);

                $this->auditLogger->record(
                    $location->tenant,
                    'social.destination.changed',
                    auth()->user(),
                    $binding,
                    [
                        'location_id' => $location->id,
                        'previous_provider_channel_id' => null,
                        'new_provider_channel_id' => $destination->external_channel_id,
                    ],
                );

                return $this->verifyBinding($binding);
            });
        });
    }

    private function assertWorkspaceMutationScopeIsExact(SocialWorkspace $workspace): void
    {
        $sharedWorkspaceCount = SocialWorkspace::query()
            ->where('tenant_id', $workspace->tenant_id)
            ->where('external_team_id', $workspace->external_team_id)
            ->where('id', '!=', $workspace->id)
            ->count();

        if ($sharedWorkspaceCount > 0) {
            throw new SocialRoutingException('Provider mutation scope is ambiguous for this shared provider workspace.');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withWorkspaceLock(SocialWorkspace $workspace, callable $callback): mixed
    {
        $lock = Cache::lock('greplio:bundle-social:workspace:'.$workspace->id, 60);

        if (! $lock->get()) {
            throw new SocialRoutingException('Provider workspace is busy. Try again.');
        }

        try {
            return $callback();
        } catch (Throwable $exception) {
            if ($exception instanceof SocialRoutingException) {
                throw $exception;
            }

            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        } finally {
            $lock->release();
        }
    }

    public function mapDestination(SocialDestination $destination, Location $location): LocationSocialDestination
    {
        if ($destination->tenant_id !== $location->tenant_id) {
            throw new SocialRoutingException('Provider destination and location belong to different tenants.');
        }

        return DB::transaction(function () use ($destination, $location): LocationSocialDestination {
            $connection = SocialConnection::query()->findOrFail($destination->social_connection_id);
            $existing = LocationSocialDestination::query()
                ->where('location_id', $location->id)
                ->where('provider', $destination->provider)
                ->where('role', SocialWorkspaceRole::PRIMARY)
                ->lockForUpdate()
                ->first();

            // One exact Google profile may not be actively mapped or verified
            // for another Greplio location, in any tenant.
            $this->bindingIntegrity->assertChannelBindable(
                (string) $destination->external_channel_id,
                $location,
                $existing?->id,
            );

            if ($existing !== null && $existing->provider_channel_id !== $destination->external_channel_id) {
                throw new SocialRoutingException('Location already has a primary destination for this platform.');
            }

            if ($existing !== null) {
                if ($existing->social_connection_id !== $destination->social_connection_id) {
                    throw new SocialRoutingException('Alternate provider identity for this destination requires explicit verification before promotion.');
                }

                $existing->update([
                    'social_workspace_id' => $connection->social_workspace_id,
                    'social_connection_id' => $destination->social_connection_id,
                    'social_destination_id' => $destination->id,
                    'status' => LocationSocialDestinationStatus::MAPPED,
                    'verified_at' => null,
                ]);

                return $existing->refresh();
            }

            $binding = LocationSocialDestination::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'social_workspace_id' => $connection->social_workspace_id,
                'social_connection_id' => $destination->social_connection_id,
                'social_destination_id' => $destination->id,
                'provider' => $destination->provider,
                'provider_channel_id' => $destination->external_channel_id,
                'role' => SocialWorkspaceRole::PRIMARY,
                'status' => LocationSocialDestinationStatus::MAPPED,
                'verified_at' => null,
                'metadata' => [
                    'source' => 'manual_mapping',
                ],
            ]);

            $this->auditLogger->record(
                $location->tenant,
                'social.destination.mapping.created',
                auth()->user(),
                $binding,
                [
                    'provider_channel_id' => $destination->external_channel_id,
                    'location_id' => $location->id,
                ],
            );

            return $binding;
        });
    }

    public function verifyBinding(LocationSocialDestination $binding): LocationSocialDestination
    {
        $channelId = (string) $binding->provider_channel_id;
        $lock = Cache::lock('greplio:binding:channel:'.sha1($channelId), 60);

        if (! $lock->get()) {
            throw new SocialRoutingException(GoogleBusinessBindingIntegrityService::CONFLICT_BUSY_MESSAGE);
        }

        try {
            return DB::transaction(function () use ($binding, $channelId): LocationSocialDestination {
                $connection = SocialConnection::query()->findOrFail($binding->social_connection_id);

                if ($connection->selected_channel_id !== $channelId) {
                    $binding->update([
                        'status' => LocationSocialDestinationStatus::NEEDS_REVIEW,
                        'verified_at' => null,
                    ]);

                    throw new SocialRoutingException('Selected provider channel does not match the stored destination.');
                }

                $location = $binding->location;
                if ($location === null) {
                    throw new SocialRoutingException('Destination binding has no location.');
                }

                // Enforce the invariant under lock: no OTHER active verified
                // publishing binding may exist for this exact Google profile.
                $otherVerified = LocationSocialDestination::query()
                    ->where('provider', $binding->provider)
                    ->where('provider_channel_id', $channelId)
                    ->where('role', SocialWorkspaceRole::PRIMARY)
                    ->where('status', LocationSocialDestinationStatus::VERIFIED)
                    ->whereNotNull('verified_at')
                    ->where('id', '!=', $binding->id)
                    ->lockForUpdate()
                    ->count();

                if ($otherVerified > 0) {
                    $binding->update([
                        'status' => LocationSocialDestinationStatus::NEEDS_REVIEW,
                        'verified_at' => null,
                        'metadata' => array_merge($binding->metadata ?? [], [
                            'binding_conflict' => [
                                'reason' => 'already_verified_elsewhere',
                                'marked_at' => now()->toIso8601String(),
                            ],
                        ]),
                    ]);

                    throw new SocialRoutingException(GoogleBusinessBindingIntegrityService::CONFLICT_MESSAGE);
                }

                $binding->update([
                    'status' => LocationSocialDestinationStatus::VERIFIED,
                    'verified_at' => now(),
                    'metadata' => array_merge($binding->metadata ?? [], [
                        'binding_conflict' => null,
                    ]),
                ]);

                $connection->update([
                    'status' => SocialConnectionStatus::CONNECTED,
                ]);

                return $binding->refresh();
            });
        } finally {
            $lock->release();
        }
    }

    public function reconcileWorkspace(SocialWorkspace $workspace): void
    {
        $team = $this->client->getTeam($workspace->external_team_id);
        $workspace->update([
            'last_reconciled_at' => now(),
            'metadata' => array_merge($workspace->metadata ?? [], [
                'team' => $team,
            ]),
        ]);

        foreach ($team['socialAccounts'] ?? [] as $account) {
            $platform = strtoupper((string) ($account['type'] ?? ''));
            if (! in_array($platform, SocialPlatform::supported(), true)) {
                continue;
            }

            $identity = null;
            if (filled($account['userId'] ?? $account['externalId'] ?? null)) {
                $existingIdentity = SocialProviderIdentity::query()
                    ->where('tenant_id', $workspace->tenant_id)
                    ->where('provider', $platform)
                    ->where('provider_user_id', (string) ($account['userId'] ?? $account['externalId']))
                    ->first();
                $identity = SocialProviderIdentity::query()->updateOrCreate(
                    [
                        'tenant_id' => $workspace->tenant_id,
                        'provider' => $platform,
                        'provider_user_id' => (string) ($account['userId'] ?? $account['externalId']),
                    ],
                    [
                        'tenant_id' => $workspace->tenant_id,
                        'external_id' => $account['externalId'] ?? null,
                        'display_name' => $account['displayName'] ?? $account['username'] ?? null,
                        'status' => 'active',
                        'last_seen_at' => now(),
                        'metadata' => array_merge($existingIdentity?->metadata ?? [], [
                            'account_id' => $account['id'] ?? null,
                        ]),
                    ],
                );
            }

            $existingConnection = SocialConnection::query()
                ->where('social_workspace_id', $workspace->id)
                ->where('provider', $platform)
                ->first();
            $connection = SocialConnection::query()->updateOrCreate(
                [
                    'social_workspace_id' => $workspace->id,
                    'provider' => $platform,
                ],
                [
                    'tenant_id' => $workspace->tenant_id,
                    'provider_identity_id' => $identity?->id,
                    'external_social_account_id' => $account['id'] ?? null,
                    'selected_channel_id' => $this->selectedChannelId($account),
                    'status' => $this->connectionStatus($account),
                    'last_reconciled_at' => now(),
                    'last_error' => null,
                    'metadata' => array_merge($existingConnection?->metadata ?? [], [
                        'account' => $account,
                    ]),
                ],
            );

            $this->syncDestinations($connection, $account['channels'] ?? []);
        }
    }

    private function syncDestinations(SocialConnection $connection, array $channels): void
    {
        $seen = [];

        foreach ($channels as $channel) {
            $channelId = (string) ($channel['id'] ?? '');
            if ($channelId === '') {
                continue;
            }

            $identity = hash('sha256', $connection->provider.':'.$channelId);
            $destination = SocialDestination::query()->updateOrCreate(
                [
                    'social_connection_id' => $connection->id,
                    'external_channel_id' => $channelId,
                ],
                [
                    'tenant_id' => $connection->tenant_id,
                    'provider' => $connection->provider,
                    'external_destination_id' => $channel['externalId'] ?? null,
                    'name' => $channel['name'] ?? null,
                    'address' => $channel['address'] ?? null,
                    'avatar_url' => $channel['avatarUrl'] ?? null,
                    'destination_identity_hash' => $identity,
                    'status' => 'discovered',
                    'last_seen_at' => now(),
                    'metadata' => ['channel' => $channel],
                ],
            );
            $seen[] = $destination->id;
        }

        SocialDestination::query()
            ->where('social_connection_id', $connection->id)
            ->whereNotIn('id', $seen)
            ->update(['status' => 'removed']);
    }

    private function connectionStatus(array $account): string
    {
        if (filled($this->selectedChannelId($account))) {
            return SocialConnectionStatus::CONNECTED;
        }

        if (filled($account['channels'] ?? null)) {
            return SocialConnectionStatus::CONNECTED_UNMAPPED;
        }

        return SocialConnectionStatus::AUTHENTICATED_NO_CHANNEL;
    }

    private function selectedChannelId(array $account): ?string
    {
        return isset($account['selectedChannelId']) && filled($account['selectedChannelId'])
            ? (string) $account['selectedChannelId']
            : (filled($account['externalId'] ?? null) ? (string) $account['externalId'] : null);
    }

    private function workspaceForConnection(SocialConnection $connection): SocialWorkspace
    {
        return SocialWorkspace::query()->findOrFail($connection->social_workspace_id);
    }
}
