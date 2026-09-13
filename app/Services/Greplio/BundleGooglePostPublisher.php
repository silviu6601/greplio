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
use App\Services\Greplio\Demo\GreplioDemoGuardService;
use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Production-ready Google Business Profile post publisher.
 *
 * Authoritative Bundle.social API references used:
 * - Media upload (simple upload -> upload id):
 *   https://info.bundle.social/guides/building-scheduler
 *   https://info.bundle.social/api-reference/client/upload/create-upload-from-url
 * - Post create (status DRAFT|SCHEDULED, postDate UTC ISO, data.<PLATFORM>):
 *   https://info.bundle.social/api-reference/platform-parameters
 *   https://info.bundle.social/api-reference/sdk
 *   https://api.bundle.social/swagger-json (POST /api/v1/post/)
 *
 * The authoritative GOOGLE_BUSINESS post payload uses uploadIds (media upload
 * ids), topicType, languageCode, callToActionType/Url, and optional
 * event/offer fields. No guessed media objects are sent.
 *
 * Publish-now follows the official bundle.social client contract
 * (https://info.bundle.social/api-reference/cli): posts:create sends status
 * "SCHEDULED" with postDate = now (UTC ISO); only an explicit --draft sends
 * status "DRAFT". Scheduling sends status "SCHEDULED" with a future UTC
 * postDate. Bundle accepts postDate in UTC only.
 *
 * PREPARE -> REVIEW -> PUBLISH -> CONFIRM is the supported flow. This class
 * never auto-publishes: the caller must explicitly invoke publish() after the
 * customer approves. API acceptance becomes submitted/scheduled, never
 * published; only reconciliation confirmation becomes published.
 */
class BundleGooglePostPublisher
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_READY = 'ready';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_WAITING_FOR_GOOGLE = 'waiting_for_google';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PUBLISHING = 'publishing';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_FAILED_RETRYABLE = 'failed_retryable';

    public const STATUS_ARCHIVED = 'archived';

    private const RECONCILE_BACKOFF_MINUTES = 5;

    private const RECONCILE_MAX_ATTEMPTS = 48;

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

        if (! $this->hasImage($post)) {
            return ['ok' => false, 'reason' => 'A Google Business Profile post requires an image.'];
        }

        if (in_array($post->publish_status, [
            self::STATUS_SUBMITTED,
            self::STATUS_SCHEDULED,
            self::STATUS_PUBLISHING,
            self::STATUS_PUBLISHED,
        ], true)) {
            return ['ok' => false, 'reason' => 'This post is already submitted, scheduled, or published.'];
        }

        if ($post->post_type === 'event' && blank($post->event_title)) {
            return ['ok' => false, 'reason' => 'An event post requires an event title.'];
        }

        if ($post->post_type === 'offer' && blank($post->offer_coupon_code) && blank($post->offer_redeem_online_url)) {
            return ['ok' => false, 'reason' => 'An offer post requires a coupon code or redeem URL.'];
        }

        if (filled($post->cta_type) && blank($post->cta_url)) {
            return ['ok' => false, 'reason' => 'A call to action requires a URL.'];
        }

        if ($post->publish_status === self::STATUS_SCHEDULED
            && $post->scheduled_for !== null
            && ! $post->scheduled_for->isFuture()) {
            return ['ok' => false, 'reason' => 'Choose a future date and time to schedule this post.'];
        }

        $imageFileSize = $this->localMediaFileSize($post);
        if ($imageFileSize !== null && $imageFileSize > 5 * 1024 * 1024) {
            return ['ok' => false, 'reason' => 'Google Business Profile images must be 5 MB or smaller.'];
        }

        $imageDimensions = $this->imageDimensions($post);
        if ($imageDimensions !== null && ($imageDimensions[0] < 250 || $imageDimensions[1] < 250)) {
            return ['ok' => false, 'reason' => 'Google requires an image at least 250 × 250 pixels.'];
        }

        $connection = $this->connectionService->forLocation($post->location);

        if (! $connection['connected']) {
            return ['ok' => false, 'reason' => (string) ($connection['reason'] ?? 'Google publishing is not connected for this location.')];
        }

        return ['ok' => true, 'reason' => null];
    }

    /**
     * @param  string  $mode  now|schedule
     */
    public function publish(LocationSeoSuggestion $post, string $mode = 'now'): LocationSeoSuggestion
    {
        app(GreplioExternalWriteGate::class)
            ->assertOpen((int) $post->tenant_id, GreplioExternalWriteGate::WORKFLOW_GOOGLE_POST, $post);

        app(GreplioDemoGuardService::class)
            ->assertNotDemoTenantId((int) $post->tenant_id, 'google post publish');

        $assertion = $this->assertPublishable($post);

        if (! $assertion['ok']) {
            throw new InvalidArgumentException((string) $assertion['reason']);
        }

        if ($mode === 'schedule' && ($post->scheduled_for === null || ! $post->scheduled_for->isFuture())) {
            throw new InvalidArgumentException('Choose a future date and time to schedule this post.');
        }

        try {
            $target = $this->destinationResolver->resolvePrimaryDestination(
                $post->location,
                SocialPlatform::GOOGLE_BUSINESS,
            );
        } catch (SocialRoutingException $exception) {
            throw new InvalidArgumentException($exception->getMessage());
        }

        $post = $this->ensureMediaUploaded($post, $target);
        $payload = $this->buildPayload($post, $target, $mode);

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

        $isScheduled = $mode === 'schedule' && $post->scheduled_for !== null && $post->scheduled_for->isFuture();

        $post->update([
            'publish_status' => $isScheduled ? self::STATUS_SCHEDULED : self::STATUS_SUBMITTED,
            'provider_post_id' => $providerPostId,
            'publish_attempted_at' => now(),
            'provider_rejected_reason' => null,
            'reconcile_attempts' => 0,
            'next_reconcile_at' => $isScheduled
                ? $post->scheduled_for->copy()->utc()
                : now()->addMinutes(self::RECONCILE_BACKOFF_MINUTES),
        ]);

        return $post->refresh();
    }

    /**
     * Customer-safe failure message. Provider payloads/raw errors are never
     * shown to ordinary customers; this maps failures to actionable copy.
     */
    public static function customerFacingReason(Throwable $exception): string
    {
        $message = mb_strtolower((string) $exception->getMessage());

        if (str_contains($message, '250')) {
            return 'Google requires an image at least 250 × 250 pixels.';
        }

        if (str_contains($message, 'requires an image')) {
            return 'A Google Business Profile post requires an image.';
        }

        if (str_contains($message, 'destination')) {
            return 'Google publishing needs connection or verification for this location.';
        }

        if (str_contains($message, 'image')) {
            return 'The image could not be uploaded. Try again or replace the image.';
        }

        if (str_contains($message, 'schedule')) {
            return 'Fix the schedule and try again.';
        }

        if (str_contains($message, 'already submitted')) {
            return 'This post is already submitted, scheduled, or published.';
        }

        if (str_contains($message, 'without a post id')) {
            return 'Google publishing is still processing this post. Check back in a few minutes.';
        }

        return 'Google could not accept this post right now. Review the post and try again.';
    }

    public function reconcile(LocationSeoSuggestion $post): LocationSeoSuggestion
    {
        if (blank($post->provider_post_id)) {
            return $post;
        }

        if ($post->publish_status === self::STATUS_SCHEDULED
            && $post->scheduled_for !== null
            && $post->scheduled_for->isFuture()) {
            $post->update(['next_reconcile_at' => $post->scheduled_for->copy()->utc()]);

            return $post->refresh();
        }

        $post->increment('reconcile_attempts');

        try {
            $provider = $this->postClient->getPost((string) $post->provider_post_id);
        } catch (BundleSocialClientException) {
            $post->update([
                'publish_status' => self::STATUS_NEEDS_ATTENTION,
                'next_reconcile_at' => $post->reconcile_attempts < self::RECONCILE_MAX_ATTEMPTS
                    ? now()->addMinutes(self::RECONCILE_BACKOFF_MINUTES)
                    : null,
            ]);

            return $post->refresh();
        }

        $status = (string) ($provider['status'] ?? $provider['state'] ?? 'UNKNOWN');
        $mapped = $this->mapProviderStatus($status);

        if ($mapped === self::STATUS_SCHEDULED && ($post->scheduled_for === null || ! $post->scheduled_for->isFuture())) {
            $mapped = self::STATUS_PUBLISHING;
        }

        $terminal = in_array($mapped, [self::STATUS_PUBLISHED, self::STATUS_NEEDS_ATTENTION, self::STATUS_REJECTED], true);

        $post->update([
            'publish_status' => $mapped === self::STATUS_REJECTED ? self::STATUS_NEEDS_ATTENTION : $mapped,
            'published_at' => $mapped === self::STATUS_PUBLISHED ? now() : $post->published_at,
            'provider_confirmed_at' => $mapped === self::STATUS_PUBLISHED ? now() : $post->provider_confirmed_at,
            'provider_rejected_reason' => in_array($mapped, [self::STATUS_NEEDS_ATTENTION, self::STATUS_REJECTED], true)
                ? (string) ($provider['error'] ?? $provider['message'] ?? 'Google needs attention for this post.')
                : $post->provider_rejected_reason,
            'next_reconcile_at' => $terminal
                ? null
                : ($post->reconcile_attempts < self::RECONCILE_MAX_ATTEMPTS
                    ? now()->addMinutes(self::RECONCILE_BACKOFF_MINUTES)
                    : null),
        ]);

        return $post->refresh();
    }

    /**
     * Upload the post image to Bundle before creating the post.
     */
    private function ensureMediaUploaded(LocationSeoSuggestion $post, ResolvedSocialDestination $target): LocationSeoSuggestion
    {
        if ($this->uploadMatchesCurrentImage($post)) {
            return $post;
        }

        $teamId = (string) $target->workspace->external_team_id;
        $localPath = $this->localMediaAbsolutePath($post);
        $startedAt = microtime(true);
        $mode = $localPath !== null ? 'multipart' : (filled($post->post_image_url) ? 'from-url' : 'none');

        try {
            if ($localPath !== null) {
                $upload = $this->postClient->uploadMedia($teamId, $localPath);
            } elseif (filled($post->post_image_url)) {
                $upload = $this->postClient->uploadFromUrl($teamId, (string) $post->post_image_url);
            } else {
                throw new InvalidArgumentException('The post image is not available for upload.');
            }
        } catch (BundleSocialClientException $exception) {
            $this->logUpload($post, $mode, $startedAt, false, $exception);
            $post->update([
                'publish_status' => self::STATUS_FAILED_RETRYABLE,
                'provider_rejected_reason' => 'Image couldn\'t be uploaded. Replace the image or try again.',
                'publish_attempted_at' => now(),
            ]);

            throw $exception;
        }

        $uploadId = (string) ($upload['id'] ?? '');

        if (blank($uploadId)) {
            $this->logUpload($post, $mode, $startedAt, false, new InvalidArgumentException('Bundle.social media upload returned no upload id.'));

            throw new InvalidArgumentException('Bundle.social media upload returned no upload id.');
        }

        $this->logUpload($post, $mode, $startedAt, true, null);

        $post->update([
            'bundle_upload_id' => $uploadId,
            'bundle_media_url' => $this->currentImageFingerprint($post),
        ]);

        return $post->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPayload(LocationSeoSuggestion $post, ResolvedSocialDestination $target, string $mode = 'now'): array
    {
        $googleData = [
            'text' => Str::limit(trim((string) $post->suggested_post_text), 1500),
            'uploadIds' => filled($post->bundle_upload_id) ? [(string) $post->bundle_upload_id] : [],
            'topicType' => match ($post->post_type) {
                'event' => 'EVENT',
                'offer' => 'OFFER',
                default => 'STANDARD',
            },
            'languageCode' => $post->language_code ?: $this->defaultLanguage($post),
        ];

        if (filled($post->cta_type)) {
            $googleData['callToActionType'] = $post->cta_type;
            if (filled($post->cta_url)) {
                $googleData['callToActionUrl'] = $post->cta_url;
            }
        }

        if ($post->post_type === 'event') {
            $googleData['eventTitle'] = Str::limit((string) ($post->event_title ?: $post->title), 58);
            if ($post->event_start_date !== null) {
                $googleData['eventStartDate'] = $post->event_start_date->toIso8601String();
            }
            if ($post->event_end_date !== null) {
                $googleData['eventEndDate'] = $post->event_end_date->toIso8601String();
            }
        }

        if ($post->post_type === 'offer') {
            if (filled($post->offer_coupon_code)) {
                $googleData['offerCouponCode'] = Str::limit((string) $post->offer_coupon_code, 58);
            }
            if (filled($post->offer_redeem_online_url)) {
                $googleData['offerRedeemOnlineUrl'] = $post->offer_redeem_online_url;
            }
            if (filled($post->offer_terms_conditions)) {
                $googleData['offerTermsConditions'] = Str::limit((string) $post->offer_terms_conditions, 1500);
            }
        }

        $isScheduled = $mode === 'schedule' && $post->scheduled_for !== null && $post->scheduled_for->isFuture();

        return [
            'teamId' => (string) $target->workspace->external_team_id,
            'title' => Str::limit((string) ($post->title ?: $post->suggested_post_title ?: 'Greplio Google post'), 120),
            'postDate' => $isScheduled
                ? $post->scheduled_for->utc()->toIso8601String()
                : now()->utc()->toIso8601String(),
            'status' => 'SCHEDULED',
            'socialAccountTypes' => [SocialPlatform::GOOGLE_BUSINESS],
            'data' => [
                SocialPlatform::GOOGLE_BUSINESS => $googleData,
            ],
        ];
    }

    private function mapProviderStatus(string $status): string
    {
        return match (strtoupper($status)) {
            'POSTED', 'PUBLISHED', 'ACTIVE', 'CONFIRMED' => self::STATUS_PUBLISHED,
            'SCHEDULED' => self::STATUS_SCHEDULED,
            'PROCESSING', 'RETRYING', 'REVIEW' => self::STATUS_PUBLISHING,
            'ERROR', 'REJECTED', 'FAILED' => self::STATUS_REJECTED,
            'DRAFT', 'PENDING', 'WAITING' => self::STATUS_WAITING_FOR_GOOGLE,
            default => self::STATUS_NEEDS_ATTENTION,
        };
    }

    private function hasImage(LocationSeoSuggestion $post): bool
    {
        return filled($post->post_image_path)
            || $post->getMedia('post_image')->isNotEmpty()
            || filled($post->post_image_url)
            || filled($post->generated_image_path);
    }

    private function localMediaAbsolutePath(LocationSeoSuggestion $post): ?string
    {
        $media = $post->getMedia('post_image')->first();
        if ($media !== null) {
            return $media->getPath();
        }

        $path = $post->generated_image_path ?: $post->post_image_path;
        if (filled($path)) {
            $absolute = Storage::disk('public')->path((string) $path);
            if (is_file($absolute)) {
                return $absolute;
            }
        }

        // Greplio-hosted source photos (e.g. /storage/... URLs) resolve to a
        // local file and use the reliable multipart upload path instead of
        // asking Bundle to fetch a DEV URL that may not be externally reachable.
        if (filled($post->post_image_url)) {
            return $this->localPathFromStorageUrl((string) $post->post_image_url);
        }

        return null;
    }

    private function localMediaFileSize(LocationSeoSuggestion $post): ?int
    {
        $path = $this->localMediaAbsolutePath($post);

        if ($path === null) {
            return null;
        }

        $size = filesize($path);

        return $size === false ? null : $size;
    }

    /**
     * Read the actual pixel dimensions of the selected image when it is
     * locally available (upload, AI-generated, or a Greplio-hosted source
     * photo). Remote-only URLs cannot be verified cheaply and are left to
     * Bundle's authoritative validation.
     *
     * @return array{0: int, 1: int}|null
     */
    private function imageDimensions(LocationSeoSuggestion $post): ?array
    {
        $path = $this->localMediaAbsolutePath($post);

        if ($path === null && filled($post->post_image_url)) {
            $path = $this->localPathFromStorageUrl((string) $post->post_image_url);
        }

        if ($path === null) {
            return null;
        }

        $size = @getimagesize($path);

        return is_array($size) ? [(int) $size[0], (int) $size[1]] : null;
    }

    private function localPathFromStorageUrl(string $url): ?string
    {
        $marker = '/storage/';
        $position = strpos($url, $marker);

        if ($position === false) {
            return null;
        }

        $relative = substr($url, $position + strlen($marker));
        $relative = strtok($relative, '?#');

        if (! is_string($relative) || $relative === '') {
            return null;
        }

        $absolute = Storage::disk('public')->path($relative);

        return is_file($absolute) ? $absolute : null;
    }

    private function currentImageFingerprint(LocationSeoSuggestion $post): string
    {
        $media = $post->getMedia('post_image')->first();

        if ($media !== null) {
            return 'media:'.$media->getPath();
        }

        $path = $post->generated_image_path ?: $post->post_image_path;

        return filled($path) ? 'local:'.$path : 'url:'.$post->post_image_url;
    }

    private function uploadMatchesCurrentImage(LocationSeoSuggestion $post): bool
    {
        return filled($post->bundle_upload_id)
            && filled($post->bundle_media_url)
            && $post->bundle_media_url === $this->currentImageFingerprint($post);
    }

    private function logUpload(LocationSeoSuggestion $post, string $mode, float $startedAt, bool $success, ?Throwable $exception): void
    {
        $context = [
            'operation' => 'google_post_media_upload',
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => $post->id,
            'upload_mode' => $mode,
            'image_source' => $this->imageSourceLabel($post),
            'mime' => $this->localMediaMime($post),
            'size' => $this->localMediaFileSize($post),
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => $success,
            'http_status' => $exception instanceof BundleSocialClientException ? $this->statusFromMessage($exception->getMessage()) : null,
            'provider_error' => $exception ? Str::limit($exception->getMessage(), 300) : null,
        ];

        if ($success) {
            Log::info('Google post media uploaded to Bundle.', $context);

            return;
        }

        Log::warning('Google post media upload failed.', $context);
    }

    private function imageSourceLabel(LocationSeoSuggestion $post): string
    {
        if ($post->getMedia('post_image')->isNotEmpty()) {
            return 'customer_upload';
        }

        if (filled($post->generated_image_path)) {
            return 'ai_generated';
        }

        if (filled($post->post_image_path)) {
            return 'stored_path';
        }

        if (filled($post->post_image_url)) {
            return str_starts_with((string) $post->post_image_url, '/storage/') || str_contains((string) $post->post_image_url, '/storage/')
                ? 'greplio_hosted_url'
                : 'external_url';
        }

        return 'none';
    }

    private function localMediaMime(LocationSeoSuggestion $post): ?string
    {
        $path = $this->localMediaAbsolutePath($post);

        if ($path === null || ! is_file($path)) {
            return null;
        }

        $mime = mime_content_type($path);

        return is_string($mime) ? $mime : null;
    }

    private function statusFromMessage(string $message): ?int
    {
        if (preg_match('/status (\d{3})/', $message, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    public function defaultLanguage(LocationSeoSuggestion $post): string
    {
        $country = strtoupper((string) ($post->location?->country));

        return match ($country) {
            'RO' => 'ro',
            'DE' => 'de',
            'FR' => 'fr',
            'IT' => 'it',
            'ES' => 'es',
            default => 'en',
        };
    }
}
