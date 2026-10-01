<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\MarketingPlatform;
use App\Constants\MarketingPostStatus;
use App\Models\MarketingPost;
use App\Models\MarketingSocialAccount;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\BundleSocialPostClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Greplio corporate marketing publisher.
 *
 * Greplio owns intent (what/where/when/approval); bundle.social owns platform
 * OAuth and remote execution. Every call goes through the canonical
 * BundleSocialPostClient transport — there is no second HTTP client for
 * bundle.social.
 */
class MarketingBundleSocialService
{
    public function __construct(
        private readonly BundleSocialPostClient $client,
        private readonly MarketingClaimValidator $claimValidator,
    ) {}

    public function teamId(): ?string
    {
        $teamId = (string) config('services.bundle_social.marketing_team_id');

        return $teamId !== '' ? $teamId : null;
    }

    public function isConfigured(): bool
    {
        return filled(config('services.bundle_social.api_key')) && $this->teamId() !== null;
    }

    /**
     * @return array{ok: bool, status: ?string, accounts: int, error: ?string}
     */
    public function health(): array
    {
        if (! filled(config('services.bundle_social.api_key'))) {
            return ['ok' => false, 'status' => null, 'accounts' => 0, 'error' => 'not_configured'];
        }

        try {
            $response = $this->client->getHealth();
        } catch (Throwable $exception) {
            return ['ok' => false, 'status' => null, 'accounts' => 0, 'error' => $this->safeReason($exception)];
        }

        return [
            'ok' => true,
            'status' => (string) (data_get($response, 'status') ?? 'ok'),
            'accounts' => (int) MarketingSocialAccount::query()->publishing()->count(),
            'error' => null,
        ];
    }

    /**
     * Sync the configured marketing team's connected accounts into the local
     * mirror. bundle.social keeps the OAuth tokens; Greplio stores only the
     * display metadata and remote ids.
     *
     * @return array{ok: bool, synced: int, error: ?string}
     */
    public function syncAccounts(): array
    {
        $teamId = $this->teamId();

        if (! filled(config('services.bundle_social.api_key')) || $teamId === null) {
            return ['ok' => false, 'synced' => 0, 'error' => 'not_configured'];
        }

        try {
            $accounts = $this->client->getTeamSocialAccounts($teamId);
        } catch (Throwable $exception) {
            return ['ok' => false, 'synced' => 0, 'error' => $this->safeReason($exception)];
        }

        $synced = 0;

        foreach ($accounts as $account) {
            $normalized = $this->normalizeAccount($account);

            if ($normalized === null) {
                continue;
            }

            MarketingSocialAccount::query()->updateOrCreate(
                ['remote_id' => $normalized['remote_id']],
                $normalized,
            );

            $synced++;
        }

        MarketingSocialAccount::query()
            ->where('team_id', $teamId)
            ->whereNotIn('remote_id', collect($accounts)
                ->map(fn (array $account): ?string => $this->normalizeAccount($account)['remote_id'] ?? null)
                ->filter()
                ->all() ?: [''])
            ->update(['status' => 'disconnected', 'publishing_enabled' => false]);

        return ['ok' => true, 'synced' => $synced, 'error' => null];
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>|null
     */
    private function normalizeAccount(array $account): ?array
    {
        $remoteId = (string) (data_get($account, 'id') ?? '');
        $type = (string) (data_get($account, 'type') ?? '');

        if ($remoteId === '' || $type === '') {
            return null;
        }

        $platform = MarketingPlatform::fromBundle($type);

        return [
            'platform' => $platform?->value ?? $type,
            'team_id' => $this->teamId(),
            'remote_id' => $remoteId,
            'name' => data_get($account, 'displayName') ?? data_get($account, 'username'),
            'handle' => data_get($account, 'username'),
            'avatar_url' => data_get($account, 'avatarUrl'),
            'channels' => is_array(data_get($account, 'channels')) ? data_get($account, 'channels') : [],
            'status' => 'connected',
            'last_synced_at' => now(),
            'last_error' => null,
        ];
    }

    /**
     * @param  array<int, string>  $socialAccountTypes
     * @return array{ok: bool, url: ?string, error: ?string}
     */
    public function connectUrl(array $socialAccountTypes, ?string $redirectUrl = null): array
    {
        $teamId = $this->teamId();

        if (! filled(config('services.bundle_social.api_key')) || $teamId === null) {
            return ['ok' => false, 'url' => null, 'error' => 'not_configured'];
        }

        try {
            $response = $this->client->createPortalLink(array_filter([
                'teamId' => $teamId,
                'redirectUrl' => $redirectUrl,
                'socialAccountTypes' => array_values($socialAccountTypes),
            ]));
        } catch (Throwable $exception) {
            return ['ok' => false, 'url' => null, 'error' => $this->safeReason($exception)];
        }

        $url = (string) (data_get($response, 'url') ?? '');

        return $url !== ''
            ? ['ok' => true, 'url' => $url, 'error' => null]
            : ['ok' => false, 'url' => null, 'error' => 'missing_url'];
    }

    /**
     * Upload the post's primary image and persist the bundle upload id.
     *
     * @return array{ok: bool, uploadId: ?string, error: ?string}
     */
    public function uploadMedia(MarketingPost $post): array
    {
        $teamId = $this->teamId();
        $media = $post->primaryImage();

        if ($teamId === null) {
            return ['ok' => false, 'uploadId' => null, 'error' => 'team_not_configured'];
        }

        if ($media === null) {
            return ['ok' => true, 'uploadId' => null, 'error' => null];
        }

        if (filled($media->bundle_upload_id)) {
            return ['ok' => true, 'uploadId' => (string) $media->bundle_upload_id, 'error' => null];
        }

        try {
            $upload = $this->client->uploadMedia($teamId, $media->absolutePath(), $media->mime);
        } catch (Throwable $exception) {
            $media->forceFill([
                'status' => 'failed',
                'failure_reason' => $this->safeReason($exception),
            ])->save();

            return ['ok' => false, 'uploadId' => null, 'error' => 'media_upload_failed'];
        }

        $uploadId = (string) (data_get($upload, 'id') ?? '');

        if ($uploadId === '') {
            return ['ok' => false, 'uploadId' => null, 'error' => 'media_upload_missing_id'];
        }

        $media->forceFill([
            'bundle_upload_id' => $uploadId,
            'status' => 'uploaded',
            'failure_reason' => null,
        ])->save();

        return ['ok' => true, 'uploadId' => $uploadId, 'error' => null];
    }

    /**
     * Submit the post to bundle.social as a remote draft or scheduled post.
     *
     * @return array{ok: bool, remoteId: ?string, status: string, error: ?string}
     */
    public function submit(MarketingPost $post): array
    {
        $teamId = $this->teamId();

        if ($teamId === null || ! filled(config('services.bundle_social.api_key'))) {
            return $this->markNeedsAttention($post, 'bundle_social_not_configured');
        }

        if (filled($post->bundle_post_id)) {
            return ['ok' => true, 'remoteId' => (string) $post->bundle_post_id, 'status' => (string) $post->bundle_status, 'error' => null];
        }

        $validation = $this->claimValidator->validatePost($post);

        if (! $validation['ok']) {
            return $this->markNeedsAttention($post, 'claim_rejected:'.implode(',', array_slice($validation['hard_failures'], 0, 3)));
        }

        $targets = $this->targetPlatforms($post);

        if ($targets === []) {
            return $this->markNeedsAttention($post, 'no_target_platforms');
        }

        $upload = $this->uploadMedia($post);

        if (! $upload['ok']) {
            return $this->markNeedsAttention($post, 'media_not_ready:'.($upload['error'] ?? 'unknown'));
        }

        $lock = Cache::lock('marketing:bundle:submit:'.$post->referenceKey(), 120);

        if (! $lock->get()) {
            return ['ok' => false, 'remoteId' => null, 'status' => (string) $post->status, 'error' => 'locked'];
        }

        try {
            // Re-check inside the lock: another worker may have created it.
            $post->refresh();

            if (filled($post->bundle_post_id)) {
                return ['ok' => true, 'remoteId' => (string) $post->bundle_post_id, 'status' => (string) $post->bundle_status, 'error' => null];
            }

            $payload = $this->buildPayload($post, $targets, $upload['uploadId']);

            try {
                $response = $this->client->createMarketingPost($payload);
            } catch (BundleSocialClientException $exception) {
                return $this->reconcileAfterAmbiguousCreate($post, $exception);
            } catch (Throwable $exception) {
                return $this->reconcileAfterAmbiguousCreate($post, $exception);
            }

            return $this->applyRemotePost($post, $response);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<int, array{platform: string, bundle: string}>  $targets
     * @return array<string, mixed>
     */
    private function buildPayload(MarketingPost $post, array $targets, ?string $uploadId): array
    {
        $scheduledAt = $this->scheduledAtUtc($post);
        $isScheduled = $scheduledAt !== null && $scheduledAt->isFuture();

        $data = [];

        foreach ($post->variants()->get() as $variant) {
            $platform = MarketingPlatform::fromBundle($variant->platform);

            if ($platform === null) {
                continue;
            }

            $payload = is_array($variant->payload_json) ? $variant->payload_json : [];
            $payload['text'] = $payload['text'] ?? (string) $variant->text;

            if ($uploadId !== null) {
                $payload['uploadIds'] = array_values(array_unique(array_merge(
                    (array) ($payload['uploadIds'] ?? []),
                    [$uploadId],
                )));
            }

            if ($uploadId !== null && $platform === MarketingPlatform::X) {
                $payload['mediaItems'] = [[
                    'uploadId' => $uploadId,
                    'altText' => (string) ($post->primaryImage()?->alt_text ?? ''),
                ]];
            }

            $data[$platform->bundlePlatform()] = $payload;
        }

        $payload = [
            'teamId' => $this->teamId(),
            'title' => (string) $post->internal_title,
            'status' => $isScheduled ? 'SCHEDULED' : 'DRAFT',
            'referenceKey' => $post->referenceKey(),
            'socialAccountTypes' => array_values(array_unique(array_map(
                static fn (array $target): string => $target['bundle'],
                $targets,
            ))),
            'data' => $data,
        ];

        /*
         * bundle.social validates postDate on every create, including a DRAFT:
         * an empty value fails with "Invalid date, or outside the 2000-2100
         * range". Drafts therefore carry the current UTC time; only `status`
         * decides whether the post is scheduled.
         */
        $payload['postDate'] = $isScheduled
            ? $scheduledAt->toIso8601ZuluString('millisecond')
            : now()->utc()->toIso8601ZuluString('millisecond');

        return $payload;
    }

    /**
     * @return array<int, array{platform: string, bundle: string}>
     */
    public function targetPlatforms(MarketingPost $post): array
    {
        $connected = MarketingSocialAccount::query()
            ->publishing()
            ->get()
            ->mapWithKeys(static fn (MarketingSocialAccount $account): array => [
                (string) $account->platform => true,
            ]);

        $targets = [];

        foreach ($post->targetPlatformValues() as $value) {
            $platform = MarketingPlatform::tryFrom($value);

            if ($platform === null) {
                continue;
            }

            // Only publish to platforms that have a connected, publishing
            // account in the marketing team. Never invent a destination.
            if (config('services.bundle_social.api_key') && ! $connected->has($platform->value)) {
                continue;
            }

            $targets[] = ['platform' => $platform->value, 'bundle' => $platform->bundlePlatform()];
        }

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array{ok: bool, remoteId: ?string, status: string, error: ?string}
     */
    private function applyRemotePost(MarketingPost $post, array $response): array
    {
        $remote = data_get($response, 'post') ?? $response;
        $remoteId = is_array($remote) ? (string) (data_get($remote, 'id') ?? '') : '';
        $remoteStatus = is_array($remote) ? (string) (data_get($remote, 'status') ?? '') : '';

        if ($remoteId === '') {
            return $this->markNeedsAttention($post, 'missing_remote_id');
        }

        $localStatus = $this->mapRemoteStatus($remoteStatus, $remote);

        $post->forceFill([
            'bundle_post_id' => $remoteId,
            'bundle_status' => $remoteStatus,
            'status' => $localStatus->value,
            'failure_reason' => null,
        ])->save();

        $this->applyRemoteStatusToVariants($post, $remoteStatus);
        $this->createFirstComments($post, $remoteId);

        return ['ok' => true, 'remoteId' => $remoteId, 'status' => $localStatus->value, 'error' => null];
    }

    private function createFirstComments(MarketingPost $post, string $remoteId): void
    {
        if (! filled(config('services.bundle_social.api_key'))) {
            return;
        }

        foreach ($post->variants()->get() as $variant) {
            $platform = MarketingPlatform::fromBundle($variant->platform);

            if ($platform === null || ! $platform->supportsFirstComment() || blank($variant->first_comment)) {
                continue;
            }

            try {
                $this->client->createComment([
                    'teamId' => $this->teamId(),
                    'internalPostId' => $remoteId,
                    'title' => 'First comment',
                    'status' => $post->scheduled_at !== null ? 'SCHEDULED' : 'DRAFT',
                    'postDate' => $this->scheduledAtUtc($post)?->toIso8601ZuluString('millisecond')
                        ?? now()->utc()->toIso8601ZuluString('millisecond'),
                    'socialAccountTypes' => [$platform->bundlePlatform()],
                    'data' => [
                        $platform->bundlePlatform() => ['text' => (string) $variant->first_comment],
                    ],
                ]);
            } catch (Throwable $exception) {
                Log::warning('greplio.marketing.first_comment_failed', [
                    'marketing_post_uuid' => $post->uuid,
                    'platform' => $platform->value,
                    'reason' => $this->safeReason($exception),
                ]);
            }
        }
    }

    /**
     * A create that timed out may still have succeeded remotely. Reconcile by
     * stable referenceKey before ever retrying the create.
     *
     * @return array{ok: bool, remoteId: ?string, status: string, error: ?string}
     */
    private function reconcileAfterAmbiguousCreate(MarketingPost $post, Throwable $exception): array
    {
        try {
            $response = $this->client->getPostByReferenceKey($post->referenceKey());
            $remoteId = (string) (data_get($response, 'id') ?? data_get($response, 'post.id') ?? '');

            if ($remoteId !== '') {
                return $this->applyRemotePost($post, $response);
            }
        } catch (Throwable) {
            // Lookup failed too: report a truthful uncertain state.
        }

        Log::warning('greplio.marketing.publish_uncertain', [
            'marketing_post_uuid' => $post->uuid,
            'reason' => $this->safeReason($exception),
        ]);

        $post->forceFill([
            'status' => MarketingPostStatus::NEEDS_ATTENTION->value,
            'failure_reason' => 'bundle_create_uncertain',
        ])->save();

        return ['ok' => false, 'remoteId' => null, 'status' => MarketingPostStatus::NEEDS_ATTENTION->value, 'error' => 'bundle_create_uncertain'];
    }

    /**
     * Webhooks are primary; this is the recovery path.
     */
    public function reconcile(MarketingPost $post): array
    {
        if (blank($post->bundle_post_id) && blank($post->bundle_reference_key)) {
            return ['ok' => false, 'status' => (string) $post->status, 'error' => 'no_remote_identity'];
        }

        if (! filled(config('services.bundle_social.api_key'))) {
            return ['ok' => false, 'status' => (string) $post->status, 'error' => 'not_configured'];
        }

        try {
            $response = filled($post->bundle_post_id)
                ? $this->client->getPost((string) $post->bundle_post_id)
                : $this->client->getPostByReferenceKey($post->referenceKey());
        } catch (Throwable $exception) {
            return ['ok' => false, 'status' => (string) $post->status, 'error' => $this->safeReason($exception)];
        }

        $remote = data_get($response, 'post') ?? $response;
        $remoteStatus = (string) (data_get($remote, 'status') ?? '');

        return [
            'ok' => true,
            'status' => $this->applyRemotePost($post, is_array($remote) ? $remote : [])['status'],
            'error' => null,
        ];
    }

    /**
     * @return array{ok: bool, status: string, error: ?string}
     */
    public function retry(MarketingPost $post): array
    {
        if (blank($post->bundle_post_id)) {
            return $this->submit($post);
        }

        if (! filled(config('services.bundle_social.api_key'))) {
            return ['ok' => false, 'status' => (string) $post->status, 'error' => 'not_configured'];
        }

        try {
            $response = $this->client->retryPost((string) $post->bundle_post_id);
        } catch (Throwable $exception) {
            return ['ok' => false, 'status' => (string) $post->status, 'error' => $this->safeReason($exception)];
        }

        $remote = data_get($response, 'post') ?? $response;
        $result = $this->applyRemotePost($post, is_array($remote) ? $remote : []);

        return ['ok' => $result['ok'], 'status' => $result['status'], 'error' => $result['error']];
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function cancel(MarketingPost $post): array
    {
        if (blank($post->bundle_post_id) || ! filled(config('services.bundle_social.api_key'))) {
            $post->forceFill(['status' => MarketingPostStatus::CANCELLED->value])->save();

            return ['ok' => true, 'error' => null];
        }

        try {
            $this->client->deletePost((string) $post->bundle_post_id);
        } catch (Throwable $exception) {
            return ['ok' => false, 'error' => $this->safeReason($exception)];
        }

        $post->forceFill([
            'status' => MarketingPostStatus::CANCELLED->value,
            'bundle_status' => 'DELETED',
        ])->save();

        $post->variants()->update(['status' => 'cancelled']);

        return ['ok' => true, 'error' => null];
    }

    public function mapRemoteStatus(string $remoteStatus, mixed $payload = null): MarketingPostStatus
    {
        return match (strtoupper($remoteStatus)) {
            'DRAFT' => MarketingPostStatus::DRAFT,
            'SCHEDULED' => MarketingPostStatus::SCHEDULED,
            'PROCESSING' => MarketingPostStatus::PUBLISHING,
            'POSTED' => MarketingPostStatus::PUBLISHED,
            'RETRYING' => MarketingPostStatus::PUBLISHING,
            'REVIEW' => MarketingPostStatus::NEEDS_ATTENTION,
            'ERROR' => MarketingPostStatus::FAILED,
            'DELETED' => MarketingPostStatus::CANCELLED,
            default => MarketingPostStatus::SCHEDULED,
        };
    }

    private function applyRemoteStatusToVariants(MarketingPost $post, string $remoteStatus): void
    {
        $status = match (strtoupper($remoteStatus)) {
            'POSTED' => 'published',
            'ERROR' => 'failed',
            'DELETED' => 'cancelled',
            'PROCESSING', 'RETRYING', 'REVIEW' => 'scheduled',
            default => 'scheduled',
        };

        $post->variants()->update([
            'status' => $status,
            'remote_post_id' => $post->bundle_post_id,
            'published_at' => $status === 'published' ? now() : null,
        ]);
    }

    /**
     * @return array{ok: bool, remoteId: null, status: string, error: string}
     */
    private function markNeedsAttention(MarketingPost $post, string $reason): array
    {
        $post->forceFill([
            'status' => MarketingPostStatus::NEEDS_ATTENTION->value,
            'failure_reason' => $reason,
        ])->save();

        return ['ok' => false, 'remoteId' => null, 'status' => MarketingPostStatus::NEEDS_ATTENTION->value, 'error' => $reason];
    }

    private function safeReason(Throwable $exception): string
    {
        $message = $exception->getMessage();

        return mb_substr(preg_replace('/\s+/', ' ', $message) ?: 'bundle_social_error', 0, 160);
    }

    /**
     * Converts a configured local time into a UTC Carbon instance.
     */
    public function localToUtc(Carbon $local, string $timezone): Carbon
    {
        return $local->clone()->setTimezone($timezone)->utc();
    }

    /**
     * Scheduled time as UTC, or null when the post has no schedule.
     */
    public function scheduledAtUtc(MarketingPost $post): ?Carbon
    {
        $scheduledAt = $post->scheduled_at;

        return $scheduledAt !== null ? Carbon::parse((string) $scheduledAt)->utc() : null;
    }
}
