<?php

namespace App\Jobs\Greplio;

use App\Constants\MarketingPlatform;
use App\Constants\MarketingPostStatus;
use App\Models\MarketingPost;
use App\Models\MarketingPostVariant;
use App\Models\MarketingPublishEvent;
use App\Models\MarketingSocialAccount;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProcessMarketingWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public array $payload,
        public bool $signatureValid = true,
    ) {}

    public function handle(MarketingBundleSocialService $publisher): void
    {
        $type = (string) ($this->payload['type'] ?? '');
        $data = is_array($this->payload['data'] ?? null) ? $this->payload['data'] : [];

        $event = MarketingPublishEvent::query()->firstOrCreate(
            ['dedupe_key' => $this->dedupeKey($type, $data)],
            [
                'event_type' => $type,
                'remote_post_id' => $this->nullableString($data['id'] ?? null),
                'remote_status' => $this->nullableString($data['status'] ?? null),
                'signature_valid' => $this->signatureValid,
                'payload' => $this->sanitize($data),
                'processed_at' => null,
            ],
        );

        if ($event->processed_at !== null) {
            return; // Replay: already handled.
        }

        match (true) {
            str_starts_with($type, 'post.') => $this->handlePost($data, $publisher, $event),
            str_starts_with($type, 'comment.') => $this->handleComment($data, $event),
            str_starts_with($type, 'social-account.') => $this->handleSocialAccount($data, $type),
            default => null,
        };

        $event->forceFill(['processed_at' => now()])->save();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handlePost(array $data, MarketingBundleSocialService $publisher, MarketingPublishEvent $event): void
    {
        $remoteId = $this->nullableString($data['id'] ?? null);
        $remoteStatus = (string) ($data['status'] ?? '');

        $post = $this->resolvePost($data, $remoteId);

        if ($post === null) {
            Log::info('greplio.marketing.webhook_unknown_post', [
                'remote_post_id' => $remoteId,
                'event_type' => $event->event_type,
            ]);

            return;
        }

        $localStatus = $publisher->mapRemoteStatus($remoteStatus, $data);
        $error = $this->errorText($data);

        $post->forceFill([
            'bundle_post_id' => $remoteId ?: $post->bundle_post_id,
            'bundle_status' => $remoteStatus !== '' ? $remoteStatus : $post->bundle_status,
            'status' => $localStatus->value,
            'published_at' => $localStatus === MarketingPostStatus::PUBLISHED ? ($post->published_at ?? now()) : $post->published_at,
            'failed_at' => $localStatus === MarketingPostStatus::FAILED ? ($post->failed_at ?? now()) : $post->failed_at,
            'failure_reason' => $localStatus === MarketingPostStatus::FAILED ? $error : null,
        ])->save();

        $event->forceFill(['marketing_post_id' => $post->getKey()])->save();

        $this->applyPerPlatformResults($post, $data, $localStatus);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyPerPlatformResults(MarketingPost $post, array $data, MarketingPostStatus $status): void
    {
        $external = is_array($data['externalData'] ?? null) ? $data['externalData'] : [];

        foreach ($external as $bundlePlatform => $result) {
            if (! is_array($result)) {
                continue;
            }

            $platform = MarketingPlatform::fromBundle((string) $bundlePlatform);

            if ($platform === null) {
                continue;
            }

            MarketingPostVariant::query()
                ->where('marketing_post_id', $post->getKey())
                ->where('platform', $platform->value)
                ->update([
                    'remote_post_id' => $this->nullableString($result['id'] ?? null) ?? $post->bundle_post_id,
                    'remote_url' => $this->nullableString($result['permalink'] ?? null),
                    'status' => match ($status) {
                        MarketingPostStatus::PUBLISHED => 'published',
                        MarketingPostStatus::FAILED => 'failed',
                        MarketingPostStatus::CANCELLED => 'cancelled',
                        default => 'scheduled',
                    },
                    'published_at' => $status === MarketingPostStatus::PUBLISHED ? now() : null,
                ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handleComment(array $data, MarketingPublishEvent $event): void
    {
        $post = $this->resolvePost($data, $this->nullableString($data['internalPostId'] ?? null));

        if ($post !== null) {
            $event->forceFill(['marketing_post_id' => $post->getKey()])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handleSocialAccount(array $data, string $type): void
    {
        $remoteId = $this->nullableString($data['id'] ?? null);

        if ($remoteId === null) {
            return;
        }

        $platform = MarketingPlatform::fromBundle((string) ($data['type'] ?? ''));

        $attributes = [
            'platform' => $platform?->value ?? (string) ($data['type'] ?? ''),
            'team_id' => $this->nullableString($data['teamId'] ?? null),
            'name' => $this->nullableString($data['displayName'] ?? $data['username'] ?? null),
            'handle' => $this->nullableString($data['username'] ?? null),
            'avatar_url' => $this->nullableString($data['avatarUrl'] ?? null),
            'channels' => is_array($data['channels'] ?? null) ? $data['channels'] : [],
            'last_synced_at' => now(),
        ];

        if ($type === 'social-account.deleted') {
            $attributes['status'] = 'disconnected';
            $attributes['publishing_enabled'] = false;
            $attributes['last_error'] = 'Disconnected remotely.';
        } else {
            $attributes['status'] = 'connected';
        }

        MarketingSocialAccount::query()->updateOrCreate(['remote_id' => $remoteId], $attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolvePost(array $data, ?string $remoteId): ?MarketingPost
    {
        if ($remoteId !== null) {
            $post = MarketingPost::query()->where('bundle_post_id', $remoteId)->first();

            if ($post !== null) {
                return $post;
            }
        }

        $referenceKey = $this->nullableString($data['referenceKey'] ?? null);

        if ($referenceKey !== null) {
            return MarketingPost::query()->where('bundle_reference_key', $referenceKey)->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function errorText(array $data): ?string
    {
        foreach (['errorsVerbose', 'errors', 'error'] as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return Str::limit($value, 500, '');
            }

            if (is_array($value) && $value !== []) {
                return Str::limit((string) json_encode($value), 500, '');
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitize(array $data): array
    {
        $safe = $data;
        unset($safe['accessToken'], $safe['refreshToken'], $safe['secret'], $safe['expiresAt']);

        return $safe;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function dedupeKey(string $type, array $data): string
    {
        return hash('sha256', implode('|', [
            $type,
            (string) ($data['id'] ?? ''),
            (string) ($data['status'] ?? ''),
            (string) ($data['updatedAt'] ?? $data['postedDate'] ?? ''),
        ]));
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function failed(Throwable $exception): void
    {
        Log::error('greplio.marketing.webhook_failed', [
            'event_type' => $this->payload['type'] ?? null,
            'reason' => $exception->getMessage(),
        ]);
    }
}
