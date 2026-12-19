<?php

namespace App\Services\Prospects;

use App\Models\FreeAuditConnection;
use App\Models\Location;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FreeAuditConnectionService
{
    public function __construct(
        private readonly BundleSocialClient $client,
        private readonly GoogleBusinessConnectionService $connections,
    ) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    public function regenerationAllowed(): bool
    {
        return (bool) config('services.free_audit.allow_regeneration', false);
    }

    /**
     * @return array{connection: FreeAuditConnection, url: string, state: string}
     */
    public function start(): array
    {
        if (! $this->isConfigured()) {
            throw new BundleSocialException(null, 'Google connection is not configured.');
        }

        $team = $this->client->createTeam('Greplio free audit');
        $teamId = (string) ($team['id'] ?? '');

        if ($teamId === '') {
            throw new BundleSocialException(null, 'Google connection could not be prepared.');
        }

        $state = Str::random(64);
        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => $teamId,
            'state_hash' => hash('sha256', $state),
            'status' => 'pending',
            'expires_at' => now()->addMinutes($this->connectionTtlMinutes()),
        ]);
        $callback = route('free-audit.google.callback', ['state' => $state]);
        $authorization = $this->client->connectGoogleBusinessAccount($teamId, $callback);
        $url = (string) ($authorization['url'] ?? '');
        $parts = parse_url($url);

        if (
            ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== 'accounts.google.com'
        ) {
            throw new BundleSocialException(null, 'Google connection could not be started.');
        }

        return ['connection' => $connection, 'url' => $url, 'state' => $state];
    }

    /**
     * Reuse an existing pending connection instead of creating a new
     * bundle.social team on every duplicate submit. A fresh one-time OAuth
     * state is issued for the same team.
     *
     * @return array{connection: FreeAuditConnection, url: string, state: string}
     */
    public function resume(FreeAuditConnection $connection): array
    {
        if (! $this->isConfigured()) {
            throw new BundleSocialException(null, 'Google connection is not configured.');
        }

        if (blank($connection->team_id)) {
            return $this->start();
        }

        $state = Str::random(64);
        $connection->forceFill([
            'state_hash' => hash('sha256', $state),
            'status' => 'pending',
            'state_consumed_at' => null,
            'last_error' => null,
            'expires_at' => now()->addMinutes($this->connectionTtlMinutes()),
        ])->save();
        $callback = route('free-audit.google.callback', ['state' => $state]);
        $authorization = $this->client->connectGoogleBusinessAccount((string) $connection->team_id, $callback);
        $url = (string) ($authorization['url'] ?? '');
        $parts = parse_url($url);

        if (
            ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== 'accounts.google.com'
        ) {
            throw new BundleSocialException(null, 'Google connection could not be started.');
        }

        return ['connection' => $connection, 'url' => $url, 'state' => $state];
    }

    /**
     * Atomically consume a callback state and bind it to the originating
     * authorized session. A state can only be consumed once.
     */
    public function resolveByState(string $state, ?string $sessionStateHash = null): FreeAuditConnection
    {
        if (strlen($state) < 40 || strlen($state) > 128) {
            throw new BundleSocialException(null, 'This Google connection request expired or is no longer valid.');
        }

        $stateHash = hash('sha256', $state);

        if ($sessionStateHash !== null && ! hash_equals($stateHash, $sessionStateHash)) {
            throw new BundleSocialException(null, 'This Google connection request does not match your session.');
        }

        return DB::transaction(function () use ($stateHash): FreeAuditConnection {
            $connection = FreeAuditConnection::query()
                ->where('state_hash', $stateHash)
                ->whereNull('state_consumed_at')
                ->lockForUpdate()
                ->first();

            if (! $connection instanceof FreeAuditConnection || ! $connection->isUsable()) {
                throw new BundleSocialException(null, 'This Google connection request expired or is no longer valid.');
            }

            $connection->forceFill(['state_consumed_at' => now()])->save();

            return $connection;
        });
    }

    /**
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function channels(FreeAuditConnection $connection): array
    {
        return $this->connections->freeAuditChannels((string) $connection->team_id);
    }

    /**
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}
     */
    public function selectChannel(FreeAuditConnection $connection, string $channelId): array
    {
        if (! $connection->isUsable()) {
            throw new BundleSocialException(null, 'This Google connection has expired. Please connect Google again.');
        }

        if (! $this->regenerationAllowed() && $this->recentlyCompleted($channelId)) {
            throw ValidationException::withMessages([
                'location' => __('This Google location already received a free audit recently. Please activate Greplio to continue.'),
            ]);
        }

        if ($connection->selected_channel_id === $channelId && filled($connection->selected_channel_name)) {
            return [
                'id' => (string) $connection->selected_channel_id,
                'name' => (string) $connection->selected_channel_name,
                'address' => $connection->selected_channel_address,
                'avatar_url' => null,
            ];
        }

        $channel = $this->connections->selectFreeAuditChannel((string) $connection->team_id, $channelId);
        $connection->forceFill([
            'status' => 'selected',
            'selected_channel_id' => (string) $channel['id'],
            'selected_channel_name' => (string) ($channel['name'] ?? 'Google Business Profile'),
            'selected_channel_address' => $channel['address'] ?? null,
        ])->save();

        return $channel;
    }

    public function hasInProgressReport(FreeAuditConnection $connection): bool
    {
        return $connection->reports()
            ->whereIn('status', ['queued', 'running'])
            ->exists();
    }

    public function markError(FreeAuditConnection $connection, ?string $message = null): void
    {
        $connection->forceFill([
            'status' => 'failed',
            'last_error' => $message === null ? null : mb_substr($message, 0, 500),
        ])->save();
    }

    public function markCompleted(FreeAuditConnection $connection): void
    {
        $connection->forceFill([
            'status' => 'completed',
            'last_error' => null,
        ])->save();
    }

    public function recentlyCompleted(string $channelId, ?int $days = null): bool
    {
        $days ??= (int) config('services.free_audit.one_per_location_period_days', 30);

        return FreeAuditConnection::query()
            ->where('selected_channel_id', $channelId)
            ->where('status', 'completed')
            ->where('updated_at', '>=', now()->subDays(max(1, $days)))
            ->exists();
    }

    public function cleanupExpired(): int
    {
        return DB::transaction(function (): int {
            $expired = FreeAuditConnection::query()
                ->where('expires_at', '<=', now())
                ->whereNotIn('status', ['cleaned_up'])
                ->whereNull('location_id')
                ->whereNull('tenant_id')
                ->lockForUpdate()
                ->get();

            $cleaned = 0;

            foreach ($expired as $connection) {
                if ($this->teamBelongsToManagedLocation((string) $connection->team_id)) {
                    // The temporary connection was claimed into a managed
                    // location. Keep the provider team alive and mark the
                    // temporary row as consumed without disconnecting anything.
                    $connection->forceFill(['status' => 'cleaned_up'])->save();

                    continue;
                }

                $this->disconnectTeam($connection);
                $connection->forceFill(['status' => 'cleaned_up'])->save();
                $cleaned++;
            }

            return $cleaned;
        });
    }

    private function teamBelongsToManagedLocation(string $teamId): bool
    {
        if (blank($teamId)) {
            return false;
        }

        return Location::query()->where('bundle_team_id', $teamId)->exists();
    }

    private function disconnectTeam(FreeAuditConnection $connection): void
    {
        if (blank($connection->team_id) || ! $this->isConfigured()) {
            return;
        }

        try {
            $this->client->disconnectGoogleBusinessAccount((string) $connection->team_id);
        } catch (BundleSocialException) {
            // Cleanup is best effort; the short-lived team expires with the record.
        }
    }

    private function connectionTtlMinutes(): int
    {
        return max(5, (int) config('services.free_audit.connection_ttl_minutes', 30));
    }
}
