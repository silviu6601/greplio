<?php

namespace App\Console\Commands;

use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\BundleSocialPostClient;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\BundleSocial\ResolvedSocialDestination;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

#[Signature('greplio:bundle-test-gbp-post
    {--dry-run : Inspect routing and payload without making any Bundle HTTP call}
    {--connectivity-check : Read-only Bundle team and Google Business account check}
    {--draft-only : Create a Bundle DRAFT post}
    {--real-schedule : Create a Bundle SCHEDULED post}
    {--team-id= : Bundle teamId override}
    {--location-id= : Greplio location ID}
    {--greplio-location-id= : Alias for --location-id}
    {--title= : Test post title}
    {--summary= : Test post text}
    {--post-date= : ISO 8601 post date for real scheduling}
    {--json : Emit a JSON summary}')]
#[Description('Controlled DEV-only Bundle.social Google Business posting capability test.')]
class GreplioBundleTestGbpPostCommand extends Command
{
    private const DEFAULT_TITLE = 'Greplio DEV GBP posting test';

    private const DEFAULT_SUMMARY = 'This is a short DEV test post from Greplio to verify Google Business Profile scheduling through Bundle.social. Please ignore.';

    public function handle(
        BundleSocialPostClient $postClient,
        LocationSocialDestinationResolver $destinationResolver,
    ): int {
        $json = (bool) $this->option('json');
        $environment = app()->environment();

        if ($environment === 'production') {
            return $this->finish([
                'error' => 'This command refuses to run in production.',
            ], self::FAILURE, $json);
        }

        $mode = $this->resolveMode();

        if ($mode === null) {
            return $this->finish([
                'error' => 'Choose exactly one mode: --dry-run, --connectivity-check, --draft-only, or --real-schedule.',
            ], self::FAILURE, $json);
        }

        $realPostAllowed = $this->realPostAllowed();

        if ($mode === 'real_schedule' && ! $realPostAllowed) {
            return $this->finish([
                'error' => 'Real scheduling is blocked because GREPLIO_ALLOW_REAL_GBP_POST_TEST is not true.',
            ], self::FAILURE, $json);
        }

        try {
            $target = $this->resolveTarget(
                $this->nullableOption('greplio-location-id') ?? $this->nullableOption('location-id'),
                $this->nullableOption('team-id'),
                $destinationResolver,
            );
        } catch (SocialRoutingException|RuntimeException $exception) {
            return $this->finish([
                'error' => $exception->getMessage(),
            ], self::FAILURE, $json);
        }

        if (in_array($mode, ['draft_only', 'real_schedule'], true) && $target['routing'] === null) {
            return $this->finish([
                'error' => 'Draft and real post modes require a Greplio location with a verified primary Google Business destination.',
            ], self::FAILURE, $json);
        }

        $title = $this->nullableOption('title') ?? self::DEFAULT_TITLE;
        $summary = $this->nullableOption('summary') ?? self::DEFAULT_SUMMARY;
        $postDate = $this->postDate($mode);

        if ($postDate === null) {
            return $this->finish([
                'error' => 'Real scheduling requires a valid future --post-date value.',
            ], self::FAILURE, $json);
        }

        $payload = $this->postPayload($target['team_id'], $title, $summary, $postDate, $mode);

        if ($mode === 'dry_run') {
            return $this->finish([
                'mode' => 'dry_run',
                'environment' => $environment,
                'public_real_post_allowed' => $realPostAllowed,
                'bundle' => $this->safeBundleConfig(),
                'target' => $this->safeTarget($target, null, null),
                'payload' => $payload,
                'http_calls' => 0,
            ], self::SUCCESS, $json);
        }

        if (! $this->bundleIsConfigured()) {
            return $this->finish([
                'error' => 'Bundle.social is not fully configured for external calls.',
            ], self::FAILURE, $json);
        }

        try {
            $team = $postClient->getTeam($target['team_id']);
            $account = $postClient->getSocialAccountByType($target['team_id'], SocialPlatform::GOOGLE_BUSINESS);
        } catch (BundleSocialClientException $exception) {
            return $this->finish([
                'mode' => $mode,
                'error' => $exception->getMessage(),
            ], self::FAILURE, $json);
        }

        if (($account['type'] ?? null) !== SocialPlatform::GOOGLE_BUSINESS || blank($account['id'] ?? null)) {
            return $this->finish([
                'mode' => $mode,
                'error' => 'No connected Bundle.social Google Business account was found for this team.',
            ], self::FAILURE, $json);
        }

        if ($target['routing'] !== null && ! $this->mappedChannelIsPresent($account, $target['routing'])) {
            return $this->finish([
                'mode' => $mode,
                'error' => 'The connected Google Business account does not expose the mapped Greplio destination channel.',
            ], self::FAILURE, $json);
        }

        if ($mode === 'connectivity_check') {
            return $this->finish([
                'mode' => 'connectivity_check',
                'team' => $this->safeTeam($team),
                'target' => $this->safeTarget($target, $team, $account),
                'google_business_account' => $this->safeAccount($account),
                'status' => 'connected',
            ], self::SUCCESS, $json);
        }

        try {
            $created = $postClient->createPost($payload);
        } catch (BundleSocialClientException $exception) {
            return $this->finish([
                'mode' => $mode,
                'team_id' => $target['team_id'],
                'error' => $exception->getMessage(),
            ], self::FAILURE, $json);
        }

        $bundlePostId = (string) ($created['id'] ?? '');

        if ($bundlePostId === '') {
            return $this->finish([
                'mode' => $mode,
                'team_id' => $target['team_id'],
                'error' => 'Bundle.social returned a successful response without a post id.',
            ], self::FAILURE, $json);
        }

        try {
            $verified = $postClient->getPost($bundlePostId);
        } catch (BundleSocialClientException $exception) {
            return $this->finish([
                'mode' => $mode,
                'bundle_post_id' => $bundlePostId,
                'error' => 'Post was created, but status verification failed: '.$exception->getMessage(),
            ], self::FAILURE, $json);
        }

        $status = (string) ($verified['status'] ?? $created['status'] ?? 'UNKNOWN');

        if ($status === 'ERROR') {
            return $this->finish([
                'mode' => $mode,
                'bundle_post_id' => $bundlePostId,
                'bundle_post_status' => $status,
                'error' => 'Bundle.social reported the post as ERROR.',
            ], self::FAILURE, $json);
        }

        return $this->finish([
            'mode' => $mode,
            'team_id' => $target['team_id'],
            'bundle_post_id' => $bundlePostId,
            'bundle_post_status' => $status,
            'created_status' => $created['status'] ?? null,
            'verified_status' => $verified['status'] ?? null,
            'public_real_post_attempted' => $mode === 'real_schedule',
            'payload' => $payload,
        ], self::SUCCESS, $json);
    }

    private function resolveMode(): ?string
    {
        $modes = array_filter([
            'dry_run' => (bool) $this->option('dry-run'),
            'connectivity_check' => (bool) $this->option('connectivity-check'),
            'draft_only' => (bool) $this->option('draft-only'),
            'real_schedule' => (bool) $this->option('real-schedule'),
        ]);

        if (count($modes) > 1) {
            return null;
        }

        if ($modes === []) {
            return 'dry_run';
        }

        return (string) array_key_first($modes);
    }

    private function realPostAllowed(): bool
    {
        return filter_var(env('GREPLIO_ALLOW_REAL_GBP_POST_TEST'), FILTER_VALIDATE_BOOL) === true;
    }

    /**
     * @return array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}
     */
    private function resolveTarget(
        ?string $locationId,
        ?string $teamId,
        LocationSocialDestinationResolver $destinationResolver,
    ): array {
        $location = null;
        $routing = null;

        if (filled($locationId)) {
            $location = Location::query()->find($locationId);

            if ($location === null) {
                throw new SocialRoutingException('No Greplio location was found for the supplied id.');
            }

            $routing = $destinationResolver->resolvePrimaryDestination(
                $location,
                SocialPlatform::GOOGLE_BUSINESS,
            );

            if (blank($routing->workspace->external_team_id)) {
                throw new SocialRoutingException('The resolved social workspace has no Bundle team id.');
            }

            if (filled($teamId) && $teamId !== $routing->workspace->external_team_id) {
                throw new SocialRoutingException('The supplied team id does not match the verified location destination.');
            }

            $teamId = $routing->workspace->external_team_id;
        }

        if (blank($teamId)) {
            throw new RuntimeException('A --team-id or a mapped --greplio-location-id is required.');
        }

        return [
            'team_id' => (string) $teamId,
            'location' => $location,
            'routing' => $routing,
        ];
    }

    private function postDate(string $mode): ?string
    {
        $input = $this->nullableOption('post-date');

        if ($mode !== 'real_schedule') {
            return now()->utc()->toIso8601String();
        }

        try {
            $date = filled($input)
                ? Carbon::parse($input)->utc()
                : now()->utc()->addMinutes(30);
        } catch (Throwable) {
            return null;
        }

        if ($date->lessThanOrEqualTo(now()->utc())) {
            return null;
        }

        return $date->toIso8601String();
    }

    /**
     * @return array<string, mixed>
     */
    private function postPayload(string $teamId, string $title, string $summary, string $postDate, string $mode): array
    {
        return [
            'teamId' => $teamId,
            'title' => $title,
            'postDate' => $postDate,
            'status' => $mode === 'real_schedule' ? 'SCHEDULED' : 'DRAFT',
            'socialAccountTypes' => [SocialPlatform::GOOGLE_BUSINESS],
            'data' => [
                SocialPlatform::GOOGLE_BUSINESS => [
                    'text' => $summary,
                    'topicType' => 'STANDARD',
                    'languageCode' => 'en',
                ],
            ],
        ];
    }

    private function bundleIsConfigured(): bool
    {
        return (bool) config('services.bundle_social.enabled')
            && filled(config('services.bundle_social.base_url'))
            && filled(config('services.bundle_social.api_key'));
    }

    /**
     * @return array<string, bool|string>
     */
    private function safeBundleConfig(): array
    {
        return [
            'enabled' => (bool) config('services.bundle_social.enabled'),
            'base_url_configured' => filled(config('services.bundle_social.base_url')),
            'api_key_present' => filled(config('services.bundle_social.api_key')),
        ];
    }

    /**
     * @param  array<string, mixed>  $team
     * @return array<string, mixed>
     */
    private function safeTeam(array $team): array
    {
        return [
            'id' => $team['id'] ?? null,
            'name' => $team['name'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    private function safeAccount(array $account): array
    {
        $channels = array_values(array_filter(
            (array) ($account['channels'] ?? []),
            fn (mixed $channel): bool => is_array($channel),
        ));

        return [
            'id' => $account['id'] ?? null,
            'type' => $account['type'] ?? null,
            'team_id' => $account['teamId'] ?? null,
            'display_name' => $account['displayName'] ?? $account['username'] ?? null,
            'channel_count' => count($channels),
            'channels' => array_map(
                fn (array $channel): array => [
                    'id' => $channel['id'] ?? null,
                    'name' => $channel['name'] ?? null,
                    'address' => $channel['address'] ?? null,
                ],
                $channels,
            ),
        ];
    }

    /**
     * @param  array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}  $target
     * @param  array<string, mixed>|null  $team
     * @param  array<string, mixed>|null  $account
     * @return array<string, mixed>
     */
    private function safeTarget(array $target, ?array $team, ?array $account): array
    {
        $routing = $target['routing'];
        $summary = [
            'team_id' => $target['team_id'],
            'team_name' => $team['name'] ?? $routing?->workspace->name,
            'greplio_location_id' => $target['location']?->id,
            'greplio_location_name' => $target['location']?->name,
            'bundle_social_account_id' => $account['id'] ?? $routing?->connection->external_social_account_id,
            'provider_channel_id' => $routing?->channelId(),
            'binding_status' => $routing?->binding->status,
            'connection_status' => $routing?->connection->status,
        ];

        return array_filter($summary, fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $account
     */
    private function mappedChannelIsPresent(array $account, ResolvedSocialDestination $routing): bool
    {
        $channelIds = collect($account['channels'] ?? [])
            ->filter(fn (mixed $channel): bool => is_array($channel))
            ->map(fn (array $channel): string => (string) ($channel['id'] ?? ''))
            ->filter()
            ->values();

        return $channelIds->contains($routing->channelId());
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function finish(array $summary, int $exitCode, bool $json): int
    {
        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $exitCode;
    }

    private function nullableOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
