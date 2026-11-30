<?php

namespace App\Services\GoogleBusiness;

use App\Constants\GoogleConnectionStatus;
use App\Models\Location;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Per-location Google Business Profile onboarding through bundle.social.
 *
 * Greplio owns the local location record; bundle.social owns OAuth, tokens and
 * the remote Google account. One bundle.social team is created per location so
 * customer accounts stay isolated.
 */
class GoogleBusinessConnectionService
{
    public function __construct(private readonly BundleSocialClient $client) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * Create (once) the isolated bundle.social team for this location.
     */
    public function ensureTeam(Location $location): string
    {
        if (filled($location->bundle_team_id)) {
            return (string) $location->bundle_team_id;
        }

        $lock = Cache::lock('google-business-team:'.$location->getKey(), 30);

        if (! $lock->get()) {
            throw new BundleSocialException(null, 'Google connection is already being prepared.');
        }

        try {
            $location->refresh();

            if (filled($location->bundle_team_id)) {
                return (string) $location->bundle_team_id;
            }

            $teamName = Str::limit(trim('Greplio - '.$location->name), 80, '');
            $team = $this->client->createTeam(mb_strlen($teamName) >= 3 ? $teamName : 'Greplio location');
            $teamId = (string) ($team['id'] ?? '');

            if ($teamId === '') {
                throw new BundleSocialException(null, 'Google connection could not be prepared.');
            }

            $location->forceFill(['bundle_team_id' => $teamId])->save();

            return $teamId;
        } finally {
            $lock->release();
        }
    }

    public function connectUrl(Location $location, string $returnUrl): string
    {
        $teamId = $this->ensureTeam($location);

        $portal = $this->client->createPortalLink([
            'teamId' => $teamId,
            'socialAccountTypes' => ['GOOGLE_BUSINESS'],
            'redirectUrl' => $returnUrl,
            'expiresIn' => 30,
            'hidePoweredBy' => true,
        ]);

        $url = (string) ($portal['url'] ?? '');

        if ($url === '') {
            throw new BundleSocialException(null, 'Google connection could not be started.');
        }

        $location->forceFill([
            'google_connection_status' => GoogleConnectionStatus::CONNECTING->value,
        ])->save();

        return $url;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function googleAccount(Location $location): ?array
    {
        if (blank($location->bundle_team_id)) {
            return null;
        }

        $account = $this->client->getGoogleBusinessAccount((string) $location->bundle_team_id);

        if ($account !== null) {
            $location->forceFill([
                'google_account_id' => $account['id'] ?? null,
                'google_connection_status' => $location->google_location_id !== null
                    ? GoogleConnectionStatus::CONNECTED->value
                    : GoogleConnectionStatus::CONNECTING->value,
            ])->save();
        }

        return $account;
    }

    /**
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function channels(Location $location): array
    {
        $account = $this->googleAccount($location);

        if ($account === null || ! is_array($account['channels'] ?? null)) {
            return [];
        }

        return collect($account['channels'])
            ->filter(static fn ($channel): bool => is_array($channel) && filled($channel['id'] ?? null))
            ->map(static fn (array $channel): array => [
                'id' => (string) $channel['id'],
                'name' => (string) ($channel['name'] ?? $channel['username'] ?? 'Google Business Profile'),
                'address' => filled($channel['address'] ?? null) ? (string) $channel['address'] : null,
                'avatar_url' => filled($channel['avatarUrl'] ?? null) ? (string) $channel['avatarUrl'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}
     */
    public function connectLocation(Location $location, string $channelId): array
    {
        $channel = collect($this->channels($location))->firstWhere('id', $channelId);

        if ($channel === null) {
            throw ValidationException::withMessages([
                'location' => __("I couldn't find that Google location. Please try again."),
            ]);
        }

        $location->forceFill([
            'google_location_id' => $channel['id'],
            'google_location_name' => $channel['name'],
            'google_location_address' => $channel['address'],
            'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
            'google_connected_at' => now(),
        ])->save();

        return $channel;
    }

    public function markError(Location $location): void
    {
        $location->forceFill([
            'google_connection_status' => GoogleConnectionStatus::ERROR->value,
        ])->save();
    }
}
