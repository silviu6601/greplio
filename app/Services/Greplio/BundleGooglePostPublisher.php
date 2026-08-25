<?php

namespace App\Services\Greplio;

use App\Constants\SocialPlatform;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\BundleSocialPostClient;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\BundleSocial\ResolvedSocialDestination;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Production-ready Google Business Profile post publisher.
 *
 * PREPARE -> REVIEW -> PUBLISH -> CONFIRM is the supported flow. This class
 * never auto-publishes: the caller must explicitly invoke publish() after the
 * customer approves, and publication is only confirmed by reconciliation.
 */
class BundleGooglePostPublisher
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_READY = 'ready';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_WAITING_FOR_GOOGLE = 'waiting_for_google';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_FAILED_RETRYABLE = 'failed_retryable';

    public function __construct(
        private readonly LocationSocialDestinationResolver $destinationResolver,
        private readonly BundleSocialPostClient $postClient,
        private readonly BundleGoogleBusinessConnectionService $connectionService,
    ) {}

    /**
     * @return array{ok: bool, reason: ?string}
     */
    public function assertPublishable(LocationSeoSuggestion $post): array
    {
        if ($post->location_id === null || $post->location === null) {
            return ['ok' => false, 'reason' => 'The post has no location.'];
        }

        if (blank($post->suggested_post_text)) {
            return ['ok' => false, 'reason' => 'The post has no copy to publish.'];
        }

        if (blank($post->post_image_url)) {
            return ['ok' => false, 'reason' => 'A Google Business Profile post requires an image.'];
        }

        if (in_array($post->publish_status, [
            self::STATUS_SUBMITTED,
            self::STATUS_WAITING_FOR_GOOGLE,
            self::STATUS_PUBLISHED,
        ], true)) {
            return ['ok' => false, 'reason' => 'This post is already submitted or published.'];
        }

        $connection = $this->connectionService->forLocation($post->location);

        if (! $connection['connected']) {
            return ['ok' => false, 'reason' => (string) ($connection['reason'] ?? 'Google publishing is not connected for this location.')];
        }

        return ['ok' => true, 'reason' => null];
    }

    public function publish(LocationSeoSuggestion $post): LocationSeoSuggestion
    {
        $assertion = $this->assertPublishable($post);

        if (! $assertion['ok']) {
            throw new InvalidArgumentException((string) $assertion['reason']);
        }

        try {
            $target = $this->destinationResolver->resolvePrimaryDestination(
                $post->location,
                SocialPlatform::GOOGLE_BUSINESS,
            );
        } catch (SocialRoutingException $exception) {
            throw new InvalidArgumentException($exception->getMessage());
        }

        $payload = $this->buildPayload($post, $target);

        try {
            $created = $this->postClient->createPost($payload);
        } catch (BundleSocialClientException $exception) {
            $post->update([
                'publish_status' => self::STATUS_FAILED_RETRYABLE,
                'provider_rejected_reason' => $exception->getMessage(),
                'publish_attempted_at' => now(),
            ]);

            throw $exception;
        }

        $providerPostId = (string) ($created['id'] ?? '');

        if ($providerPostId === '') {
            $post->update([
                'publish_status' => self::STATUS_NEEDS_ATTENTION,
                'provider_rejected_reason' => 'Bundle.social returned a response without a post id.',
                'publish_attempted_at' => now(),
            ]);

            throw new InvalidArgumentException('Bundle.social returned a response without a post id.');
        }

        $post->update([
            'publish_status' => self::STATUS_SUBMITTED,
            'provider_post_id' => $providerPostId,
            'publish_attempted_at' => now(),
            'provider_rejected_reason' => null,
        ]);

        return $post->refresh();
    }

    public function reconcile(LocationSeoSuggestion $post): LocationSeoSuggestion
    {
        if (blank($post->provider_post_id)) {
            return $post;
        }

        try {
            $provider = $this->postClient->getPost((string) $post->provider_post_id);
        } catch (BundleSocialClientException) {
            $post->update(['publish_status' => self::STATUS_NEEDS_ATTENTION]);

            return $post->refresh();
        }

        $status = (string) ($provider['status'] ?? $provider['state'] ?? 'UNKNOWN');
        $mapped = $this->mapProviderStatus($status);

        $post->update([
            'publish_status' => $mapped,
            'published_at' => $mapped === self::STATUS_PUBLISHED ? now() : $post->published_at,
            'provider_confirmed_at' => $mapped === self::STATUS_PUBLISHED ? now() : $post->provider_confirmed_at,
            'provider_rejected_reason' => $mapped === self::STATUS_REJECTED
                ? (string) ($provider['message'] ?? $provider['error'] ?? 'Google rejected this post.')
                : $post->provider_rejected_reason,
        ]);

        return $post->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPayload(LocationSeoSuggestion $post, ResolvedSocialDestination $target): array
    {
        $copy = Str::limit(trim((string) $post->suggested_post_text), 1500);

        $googleData = [
            'text' => $copy,
            'topicType' => 'STANDARD',
            'languageCode' => 'en',
        ];

        if (filled($post->post_image_url)) {
            // Media schema field name is provider-unverified in this repository.
            // It is included as an explicit optional image contract; update here
            // once the authoritative Bundle API schema is confirmed.
            $googleData['media'] = [[
                'url' => (string) $post->post_image_url,
                'type' => 'IMAGE',
                'altText' => (string) ($post->post_image_alt ?: $post->title),
            ]];
        }

        return [
            'teamId' => (string) $target->workspace->external_team_id,
            'title' => Str::limit((string) ($post->title ?: $post->suggested_post_title ?: 'Greplio Google post'), 120),
            'postDate' => now()->utc()->toIso8601String(),
            'status' => 'DRAFT',
            'socialAccountTypes' => [SocialPlatform::GOOGLE_BUSINESS],
            'data' => [
                SocialPlatform::GOOGLE_BUSINESS => $googleData,
            ],
        ];
    }

    private function mapProviderStatus(string $status): string
    {
        return match (strtoupper($status)) {
            'PUBLISHED', 'PUBLISH', 'ACTIVE', 'CONFIRMED' => self::STATUS_PUBLISHED,
            'ERROR', 'REJECTED', 'FAILED' => self::STATUS_REJECTED,
            'DRAFT', 'SCHEDULED', 'PROCESSING', 'PENDING', 'SUBMITTED', 'WAITING' => self::STATUS_WAITING_FOR_GOOGLE,
            default => self::STATUS_NEEDS_ATTENTION,
        };
    }
}
