<?php

namespace App\Services\GoogleBusiness;

use App\Constants\GoogleConnectionStatus;
use App\Constants\LocationOnboardingStatus;
use App\Jobs\PrepareConnectedLocation;
use App\Models\BusinessAiState;
use App\Models\Location;
use App\Models\LocationOnboarding;
use App\Models\Tenant;
use App\Services\BusinessManager\BusinessAssessmentService;
use App\Services\ProfileOptimization\ProfileRetentionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Per-location Google Business Profile onboarding through bundle.social.
 *
 * Greplio owns the local location record; bundle.social owns OAuth, tokens and
 * the remote Google account. One bundle.social team is created per location so
 * customer accounts stay isolated.
 */
class GoogleBusinessConnectionService
{
    private const CALLBACK_ATTEMPT_LIFETIME_SECONDS = 1800;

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
        return $this->ensureTeamFor($location, 'location');
    }

    public function ensureOnboardingTeam(LocationOnboarding $onboarding): string
    {
        return $this->ensureTeamFor($onboarding, 'onboarding');
    }

    private function ensureTeamFor(Location|LocationOnboarding $record, string $scope): string
    {
        if (filled($record->bundle_team_id)) {
            return (string) $record->bundle_team_id;
        }

        $lock = Cache::lock("google-business-team:{$scope}:{$record->getKey()}", 30);

        if (! $lock->get()) {
            throw new BundleSocialException(null, 'Google connection is already being prepared.');
        }

        try {
            $record->refresh();

            if (filled($record->bundle_team_id)) {
                return (string) $record->bundle_team_id;
            }

            $locationName = $record instanceof Location ? $record->name : __('Google Business Profile');
            $teamName = Str::limit(trim('Greplio - '.$locationName), 80, '');
            $team = $this->client->createTeam(mb_strlen($teamName) >= 3 ? $teamName : 'Greplio location');
            $teamId = (string) ($team['id'] ?? '');

            if ($teamId === '') {
                throw new BundleSocialException(null, 'Google connection could not be prepared.');
            }

            $record->forceFill(['bundle_team_id' => $teamId])->save();

            return $teamId;
        } finally {
            $lock->release();
        }
    }

    public function connectUrl(Location $location, string $returnUrl): string
    {
        $teamId = $this->ensureTeam($location);

        $url = $this->directAuthorizationUrl($teamId, $returnUrl);

        $location->forceFill([
            'google_connection_status' => GoogleConnectionStatus::CONNECTING->value,
        ])->save();

        return $url;
    }

    public function callbackUrl(Location|LocationOnboarding $record, Tenant $tenant): string
    {
        $attempt = Str::random(64);
        session()->put($this->callbackAttemptKey($record), [
            'token_hash' => hash('sha256', $attempt),
            'user_id' => (int) auth()->id(),
            'created_at' => now()->timestamp,
        ]);

        return route('onboarding.google.callback', [
            'tenant' => $tenant->uuid,
            $record instanceof Location ? 'location' : 'onboarding' => $record->getKey(),
            'attempt' => $attempt,
        ]);
    }

    public function consumeCallbackAttempt(Location|LocationOnboarding $record, ?string $attempt): bool
    {
        $key = $this->callbackAttemptKey($record);
        $storedAttempt = session()->get($key);

        if (
            is_array($storedAttempt)
            && isset($storedAttempt['created_at'])
            && now()->timestamp - (int) $storedAttempt['created_at'] > self::CALLBACK_ATTEMPT_LIFETIME_SECONDS
        ) {
            session()->forget($key);
        }

        if (
            blank($attempt)
            || ! is_array($storedAttempt)
            || ($storedAttempt['user_id'] ?? null) !== auth()->id()
            || ! isset($storedAttempt['token_hash'], $storedAttempt['created_at'])
            || now()->timestamp - (int) $storedAttempt['created_at'] > self::CALLBACK_ATTEMPT_LIFETIME_SECONDS
            || ! hash_equals((string) $storedAttempt['token_hash'], hash('sha256', (string) $attempt))
        ) {
            return false;
        }

        session()->forget($key);
        session()->put($this->callbackConsumedKey(
            $record instanceof Location ? 'location' : 'onboarding',
            $record->getKey(),
        ), [
            'user_id' => (int) auth()->id(),
            'consumed_at' => now()->timestamp,
        ]);

        return true;
    }

    public function hasConsumedCallbackAttempt(string $scope, int $id): bool
    {
        $attempt = session()->get($this->callbackConsumedKey($scope, $id));

        return is_array($attempt)
            && ($attempt['user_id'] ?? null) === auth()->id()
            && isset($attempt['consumed_at'])
            && now()->timestamp - (int) $attempt['consumed_at'] <= self::CALLBACK_ATTEMPT_LIFETIME_SECONDS;
    }

    public function connectUrlForOnboarding(LocationOnboarding $onboarding, string $returnUrl): string
    {
        $teamId = $this->ensureOnboardingTeam($onboarding);
        $url = $this->directAuthorizationUrl($teamId, $returnUrl);

        $onboarding->forceFill([
            'status' => LocationOnboardingStatus::CONNECTING->value,
        ])->save();

        return $url;
    }

    private function directAuthorizationUrl(string $teamId, string $returnUrl): string
    {
        $authorization = $this->client->connectGoogleBusinessAccount($teamId, $returnUrl);
        $url = (string) ($authorization['url'] ?? '');
        $parts = parse_url($url);

        if (
            ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== 'accounts.google.com'
        ) {
            throw new BundleSocialException(null, 'Google connection could not be started.');
        }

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

        if ($account === null) {
            $location->forceFill([
                'google_account_id' => null,
                'google_connection_status' => $location->googleStatus() === GoogleConnectionStatus::CONNECTED
                    ? GoogleConnectionStatus::ERROR->value
                    : $location->google_connection_status,
            ])->save();

            return null;
        }

        $this->assertAccountMatchesTeam($account, (string) $location->bundle_team_id);

        $externalId = filled($account['externalId'] ?? null)
            ? (string) $account['externalId']
            : null;
        $channels = is_array($account['channels'] ?? null)
            ? $this->normaliseChannels($account['channels'])
            : [];
        $matchingChannelCount = collect($channels)
            ->where('id', $externalId)
            ->count();
        $connectionIsHealthy = filled($location->google_location_id)
            && $externalId === (string) $location->google_location_id
            && $matchingChannelCount === 1;
        $connectionStatus = $location->google_connection_status;

        if ($connectionIsHealthy) {
            $connectionStatus = GoogleConnectionStatus::CONNECTED->value;
        } elseif ($location->googleStatus() === GoogleConnectionStatus::CONNECTED) {
            $connectionStatus = GoogleConnectionStatus::ERROR->value;
        }

        $location->forceFill([
            'google_account_id' => $account['id'] ?? null,
            'google_connection_status' => $connectionStatus,
        ])->save();

        return $account;
    }

    /**
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function channels(Location $location): array
    {
        return $this->locationChannelSelection($location)['channels'];
    }

    /**
     * List the authorized Google locations for a guest free-audit team.
     *
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function freeAuditChannels(string $teamId): array
    {
        $account = $this->client->getGoogleBusinessAccount($teamId);

        if ($account === null) {
            return [];
        }

        $this->assertAccountMatchesTeam($account, $teamId);

        return is_array($account['channels'] ?? null)
            ? $this->normaliseChannels($account['channels'])
            : [];
    }

    /**
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}
     */
    public function selectFreeAuditChannel(string $teamId, string $channelId): array
    {
        $channels = $this->freeAuditChannels($teamId);
        $channel = collect($channels)->firstWhere('id', $channelId);

        if ($channel === null) {
            throw ValidationException::withMessages([
                'location' => __("I couldn't find that Google location. Please try again."),
            ]);
        }

        try {
            $this->client->unsetGoogleBusinessChannel($teamId);
        } catch (BundleSocialException $exception) {
            if ($exception->status !== 400) {
                throw $exception;
            }
        }

        $result = $this->client->setGoogleBusinessChannel($teamId, $channelId);
        $this->assertVerifiedSelection($result, $teamId, $channelId);

        return $channel;
    }

    /**
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    public function onboardingChannels(LocationOnboarding $onboarding): array
    {
        return $this->onboardingChannelSelection($onboarding)['channels'];
    }

    /**
     * @return array{
     *     external_id: ?string,
     *     channels: array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>,
     *     selected_channel: array{id: string, name: string, address: ?string, avatar_url: ?string}|null
     * }
     */
    public function onboardingChannelSelection(LocationOnboarding $onboarding): array
    {
        if (blank($onboarding->bundle_team_id)) {
            return ['external_id' => null, 'channels' => [], 'selected_channel' => null];
        }

        $account = $this->client->getGoogleBusinessAccount((string) $onboarding->bundle_team_id);

        if ($account === null) {
            return ['external_id' => null, 'channels' => [], 'selected_channel' => null];
        }

        $this->assertAccountMatchesTeam($account, (string) $onboarding->bundle_team_id);

        $channels = is_array($account['channels'] ?? null)
            ? $this->normaliseChannels($account['channels'])
            : [];
        $externalId = filled($account['externalId'] ?? null)
            ? (string) $account['externalId']
            : null;
        $matches = array_values(array_filter(
            $channels,
            static fn (array $channel): bool => $externalId !== null && $channel['id'] === $externalId,
        ));
        $selectedChannel = count($matches) === 1 ? $matches[0] : null;

        $onboarding->forceFill([
            'google_account_id' => $account['id'] ?? $onboarding->google_account_id,
            'status' => $channels === []
                ? LocationOnboardingStatus::CONNECTING->value
                : LocationOnboardingStatus::READY->value,
        ])->save();

        return [
            'external_id' => $externalId,
            'channels' => $channels,
            'selected_channel' => $selectedChannel,
        ];
    }

    /**
     * @return array{
     *     external_id: ?string,
     *     channels: array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>,
     *     selected_channel: array{id: string, name: string, address: ?string, avatar_url: ?string}|null
     * }
     */
    public function locationChannelSelection(Location $location): array
    {
        $account = $this->googleAccount($location);

        if ($account === null) {
            return ['external_id' => null, 'channels' => [], 'selected_channel' => null];
        }

        $this->assertAccountMatchesTeam($account, (string) $location->bundle_team_id);

        $channels = is_array($account['channels'] ?? null)
            ? $this->normaliseChannels($account['channels'])
            : [];
        $externalId = filled($account['externalId'] ?? null)
            ? (string) $account['externalId']
            : null;
        $matches = array_values(array_filter(
            $channels,
            static fn (array $channel): bool => $externalId !== null && $channel['id'] === $externalId,
        ));
        $selectedChannel = count($matches) === 1 ? $matches[0] : null;

        if (
            $selectedChannel !== null
            && filled($location->google_location_id)
            && ! hash_equals((string) $location->google_location_id, $selectedChannel['id'])
        ) {
            throw ValidationException::withMessages([
                'location' => __('The Google business you selected does not match this Greplio location. Reconnect the original business or add a new location.'),
            ]);
        }

        return [
            'external_id' => $externalId,
            'channels' => $channels,
            'selected_channel' => $selectedChannel,
        ];
    }

    /**
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}
     */
    public function selectOnboardingChannel(LocationOnboarding $onboarding, string $channelId): array
    {
        if (blank($onboarding->bundle_team_id)) {
            throw new BundleSocialException(null, 'Google connection is not ready.');
        }

        $selection = $this->onboardingChannelSelection($onboarding);
        $channel = collect($selection['channels'])->firstWhere('id', $channelId);

        if ($channel === null) {
            throw ValidationException::withMessages([
                'location' => __("I couldn't find that Google location. Please try again."),
            ]);
        }

        $result = $this->client->setGoogleBusinessChannel(
            (string) $onboarding->bundle_team_id,
            $channelId,
        );

        $this->assertVerifiedSelection(
            $result,
            (string) $onboarding->bundle_team_id,
            $channelId,
        );

        return $channel;
    }

    /**
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}
     */
    public function selectLocationChannel(Location $location, string $channelId): array
    {
        if (blank($location->bundle_team_id)) {
            throw new BundleSocialException(null, 'Google connection is not ready.');
        }

        $selection = $this->locationChannelSelection($location);
        $channel = collect($selection['channels'])->firstWhere('id', $channelId);

        if ($channel === null) {
            throw ValidationException::withMessages([
                'location' => __("I couldn't find that Google location. Please try again."),
            ]);
        }

        if (
            filled($location->google_location_id)
            && ! hash_equals((string) $location->google_location_id, $channel['id'])
        ) {
            throw ValidationException::withMessages([
                'location' => __('The Google business you selected does not match this Greplio location. Reconnect the original business or add a new location.'),
            ]);
        }

        if (
            Location::query()
                ->where('google_location_id', $channel['id'])
                ->whereKeyNot($location->getKey())
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'location' => __('This Google Business Profile is already connected to a Greplio location.'),
            ]);
        }

        $result = $this->client->setGoogleBusinessChannel(
            (string) $location->bundle_team_id,
            $channelId,
        );

        $this->assertVerifiedSelection(
            $result,
            (string) $location->bundle_team_id,
            $channelId,
        );

        return $channel;
    }

    /**
     * @param  array<int, mixed>  $channels
     * @return array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}>
     */
    private function normaliseChannels(array $channels): array
    {
        return collect($channels)
            ->filter(static fn ($channel): bool => is_array($channel) && filled($channel['id'] ?? null))
            ->map(static fn (array $channel): array => [
                'id' => (string) $channel['id'],
                'name' => (string) ($channel['name'] ?? $channel['username'] ?? 'Google Business Profile'),
                'address' => Location::formatGoogleAddress(
                    filled($channel['address'] ?? null) ? (string) $channel['address'] : null,
                ),
                'avatar_url' => filled($channel['avatarUrl'] ?? null) ? (string) $channel['avatarUrl'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $account
     */
    private function assertAccountMatchesTeam(array $account, string $teamId): void
    {
        if (
            ($account['type'] ?? null) !== 'GOOGLE_BUSINESS'
            || ! filled($account['teamId'] ?? null)
            || ! hash_equals($teamId, (string) $account['teamId'])
        ) {
            throw new BundleSocialException(null, 'Google connection did not match the requested team.');
        }
    }

    /**
     * @param  array<string, mixed>  $account
     */
    private function assertVerifiedSelection(array $account, string $teamId, string $channelId): void
    {
        $this->assertAccountMatchesTeam($account, $teamId);

        if (($account['externalId'] ?? null) !== $channelId) {
            throw new BundleSocialException(null, 'Google connection did not select the requested business.');
        }

        $channels = is_array($account['channels'] ?? null)
            ? $this->normaliseChannels($account['channels'])
            : [];
        $matchingChannels = array_filter(
            $channels,
            static fn (array $channel): bool => $channel['id'] === $channelId,
        );

        if (count($matchingChannels) !== 1) {
            throw new BundleSocialException(null, 'Google connection did not select a unique business.');
        }
    }

    /**
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}
     */
    public function connectLocation(Location $location, string $channelId): array
    {
        $channel = $this->selectLocationChannel($location, $channelId);

        return $this->assignChannel($location, $channel);
    }

    /**
     * @param  array{id: string, name: string, address: ?string, avatar_url: ?string}  $channel
     * @return array{id: string, name: string, address: ?string, avatar_url: ?string}
     */
    public function assignChannel(Location $location, array $channel, ?string $accountId = null): array
    {
        $lock = Cache::lock('google-business-location:'.$channel['id'], 30);

        if (! $lock->get()) {
            throw new BundleSocialException(null, 'This Google location is already being connected.');
        }

        try {
            return DB::transaction(function () use ($location, $channel, $accountId): array {
                $lockedLocation = Location::query()->whereKey($location->getKey())->lockForUpdate()->firstOrFail();

                $duplicateExists = Location::query()
                    ->where('google_location_id', $channel['id'])
                    ->whereKeyNot($lockedLocation->getKey())
                    ->lockForUpdate()
                    ->exists();

                if ($duplicateExists) {
                    throw ValidationException::withMessages([
                        'location' => __('This Google Business Profile is already connected to a Greplio location.'),
                    ]);
                }

                if (
                    filled($lockedLocation->google_location_id)
                    && ! hash_equals((string) $lockedLocation->google_location_id, $channel['id'])
                ) {
                    throw ValidationException::withMessages([
                        'location' => __('The Google business you selected does not match this Greplio location. Reconnect the original business or add a new location.'),
                    ]);
                }

                $lockedLocation->forceFill([
                    'google_account_id' => $accountId ?? $lockedLocation->google_account_id,
                    'google_location_id' => $channel['id'],
                    'google_location_name' => $channel['name'],
                    'google_location_address' => $channel['address'],
                    'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
                    'google_connected_at' => now(),
                ])->save();

                $location->setRawAttributes($lockedLocation->getAttributes(), true);
                $userId = auth()->id();
                DB::afterCommit(static function () use ($lockedLocation, $userId): void {
                    try {
                        PrepareConnectedLocation::dispatch((int) $lockedLocation->getKey(), $userId);
                    } catch (Throwable $exception) {
                        report($exception);
                    }

                    try {
                        app(BusinessAssessmentService::class)->request($lockedLocation, 'initial');
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                });

                return $channel;
            });
        } finally {
            $lock->release();
        }
    }

    public function disconnect(Location $location): void
    {
        if (filled($location->bundle_team_id)) {
            if (! $this->isConfigured()) {
                throw new BundleSocialException(null, 'Google connection is not configured.');
            }

            $this->client->disconnectGoogleBusinessAccount((string) $location->bundle_team_id);
        }

        $location->forceFill([
            'google_connection_status' => GoogleConnectionStatus::NOT_CONNECTED->value,
            'google_connected_at' => null,
        ])->save();
        BusinessAiState::query()
            ->whereBelongsTo($location)
            ->update([
                'status' => 'disconnected',
                'assessment_status' => 'idle',
                'next_assessment_at' => null,
            ]);
        app(ProfileRetentionService::class)->purgeDisconnectedLocation($location);
    }

    public function deleteRemoteTeam(LocationOnboarding|Location $record): void
    {
        if (blank($record->bundle_team_id)) {
            return;
        }

        if (! $this->isConfigured()) {
            throw new BundleSocialException(null, 'Google connection is not configured.');
        }

        $this->client->deleteTeam((string) $record->bundle_team_id);
    }

    public function markError(Location $location): void
    {
        $location->forceFill([
            'google_connection_status' => GoogleConnectionStatus::ERROR->value,
        ])->save();
    }

    public function markOnboardingError(LocationOnboarding $onboarding): void
    {
        $onboarding->forceFill([
            'status' => LocationOnboardingStatus::ERROR->value,
        ])->save();
    }

    private function callbackAttemptKey(Location|LocationOnboarding $record): string
    {
        $scope = $record instanceof Location ? 'location' : 'onboarding';

        return "google_business_callback_attempt.{$scope}.{$record->getKey()}";
    }

    private function callbackConsumedKey(string $scope, int $id): string
    {
        return "google_business_callback_consumed.{$scope}.{$id}";
    }
}
