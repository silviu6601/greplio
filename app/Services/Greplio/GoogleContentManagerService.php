<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\SocialPlatform;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Google Content Manager orchestration.
 *
 * DETERMINISTIC DECISION + existing AI preparation:
 * - Cadence/need is decided from stored profile snapshots (same 45-day rule
 *   as GoogleProfileHealthService). The LLM never decides when to post.
 * - The selected source is an existing curated content suggestion (grounded,
 *   never invented). Source provenance is persisted on the post metadata.
 * - Copy and image are generated ONCE through the existing live-proven
 *   GooglePostTextGenerator / GooglePostImageGenerator pipelines.
 * - The result is a normal Google Post draft (LocationSeoSuggestion) that
 *   flows through the existing edit/schedule/publish/reconcile machinery.
 * - This service NEVER publishes, NEVER schedules externally, NEVER uploads
 *   media for publication, and never writes to a provider.
 *
 * Idempotency: at most ONE active manager-prepared draft per location, no
 * generation when a ready/scheduled post exists, no regeneration of fields
 * that already succeeded, and bounded retries after real failures.
 */
class GoogleContentManagerService
{
    public const MANAGER_TAG = 'greplio_content_manager_v1';

    public const MAX_RETRY_ATTEMPTS = 2;

    /**
     * Publish states that mean "the location already has content handled".
     */
    private const CONTENT_HANDLED_STATUSES = [
        BundleGooglePostPublisher::STATUS_READY,
        BundleGooglePostPublisher::STATUS_SCHEDULED,
        BundleGooglePostPublisher::STATUS_SUBMITTED,
        BundleGooglePostPublisher::STATUS_PUBLISHING,
        BundleGooglePostPublisher::STATUS_PUBLISHED,
        BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
    ];

    /**
     * Safe evergreen suggestion types the manager will prepare automatically.
     * Offer/event content is customer-verified, not manager-prepared.
     */
    private const SAFE_CONTENT_TYPES = [
        'google_post',
        'review_driven_content',
    ];

    public function __construct(
        private readonly LocationSeoSuggestionQueueService $suggestionQueue,
        private readonly LocationSocialDestinationResolver $destinationResolver,
        private readonly GooglePostTextGenerator $textGenerator,
        private readonly GooglePostImageGenerator $imageGenerator,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, Location>
     */
    public function eligibleLocations(Tenant $tenant, array $locationIds): Collection
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->get()
            ->filter(fn (Location $location): bool => $this->needsContent($location)['needed'] === true)
            ->values();
    }

    /**
     * Deterministic "does this location need a fresh Google post?" decision.
     *
     * @return array{needed: bool, reason: string, cadence_status: string, days_since_latest: ?int, ready_drafts: int, scheduled_posts: int, active_manager_draft: bool, has_destination: bool, has_candidate: bool}
     */
    public function needsContent(Location $location): array
    {
        $snapshot = LocationSeoSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $noSnapshot = $snapshot === null;
        $daysSinceLatest = $snapshot?->effectiveDaysSinceLatestPost();
        $neverPosted = ! $noSnapshot && ($snapshot->posts_count ?? null) === 0;
        $stale = ! $noSnapshot
            && ! $neverPosted
            && $daysSinceLatest !== null
            && $daysSinceLatest >= GoogleProfileHealthService::CADENCE_DAYS_THRESHOLD;

        $cadenceStatus = match (true) {
            $noSnapshot => 'no_data',
            $neverPosted => 'no_google_posts',
            $stale => 'no_recent_google_post',
            default => 'current',
        };

        $readyDrafts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_READY)
            ->count();

        $scheduledPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_SCHEDULED)
            ->count();

        $activeManagerDraft = $this->activeManagerDraft($location) !== null;
        $hasDestination = $this->hasVerifiedDestination($location);
        $hasCandidate = $this->bestCandidate($location) !== null;

        if ($location->status !== LocationStatus::ACTIVE) {
            return $this->decision(false, 'location_not_active', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        if ($noSnapshot) {
            return $this->decision(false, 'no_cadence_data', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        if ($cadenceStatus === 'current') {
            return $this->decision(false, 'cadence_current', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        if ($readyDrafts > 0) {
            return $this->decision(false, 'ready_draft_exists', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        if ($scheduledPosts > 0) {
            return $this->decision(false, 'scheduled_post_exists', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        if ($activeManagerDraft) {
            return $this->decision(false, 'active_manager_draft_exists', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        if (! $hasDestination) {
            return $this->decision(false, 'no_verified_destination', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        if (! $hasCandidate) {
            return $this->decision(false, 'no_safe_content_candidate', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
        }

        return $this->decision(true, 'cadence_stale', $cadenceStatus, $daysSinceLatest, $readyDrafts, $scheduledPosts, $activeManagerDraft, $hasDestination, $hasCandidate);
    }

    /**
     * Best grounded content input for automatic preparation, reusing the
     * curated content queue (fresh, deduplicated, used-source-excluded).
     * Ready-now candidates are preferred; otherwise a safe evergreen
     * suggestion. Returns null when no safe candidate exists.
     */
    public function bestCandidate(Location $location): ?LocationSeoSuggestion
    {
        $queue = $this->suggestionQueue->contentQueue(
            (int) $location->tenant_id,
            (int) $location->id,
        );

        $readyNow = $queue->first(fn (LocationSeoSuggestion $suggestion): bool => ! $this->suggestionQueue->requiresVerification($suggestion));

        if ($readyNow !== null) {
            return $readyNow;
        }

        return $queue->first(fn (LocationSeoSuggestion $suggestion): bool => in_array($suggestion->suggestion_type, self::SAFE_CONTENT_TYPES, true));
    }

    /**
     * The single active manager-prepared draft for a location (if any).
     */
    public function activeManagerDraft(Location $location): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
            ])
            ->where('metadata->manager->prepared_by', self::MANAGER_TAG)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Idempotent, bounded preparation for ONE location.
     *
     * @return array{status: string, reason: string, post: ?LocationSeoSuggestion}
     */
    public function prepareForLocation(Location $location, bool $allowAi = true): array
    {
        $lock = Cache::lock('greplio-content-manager:'.$location->id, 120);

        if (! $lock->get()) {
            return ['status' => 'skipped', 'reason' => 'another_preparation_in_progress', 'post' => null];
        }

        try {
            return $this->prepareForLocationLocked($location, $allowAi);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function prepareForTenant(Tenant $tenant, array $locationIds, bool $allowAi = true): array
    {
        $summary = [
            'locations_checked' => 0,
            'eligible' => 0,
            'prepared' => 0,
            'blocked' => [],
            'skipped' => [],
            'post_ids' => [],
            'text_ai_calls' => 0,
            'image_ai_calls' => 0,
        ];

        foreach ($locationIds as $locationId) {
            $location = Location::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($locationId)
                ->first();

            if ($location === null) {
                continue;
            }

            $summary['locations_checked']++;
            $decision = $this->needsContent($location);

            if (! $decision['needed']) {
                $summary['skipped'][(string) $locationId] = $decision['reason'];

                continue;
            }

            $summary['eligible']++;
            $result = $this->prepareForLocation($location, $allowAi);

            if ($result['status'] === 'created') {
                $summary['prepared']++;
                $summary['post_ids'][] = (int) $result['post']->id;
                $summary['text_ai_calls'] += (int) data_get($result['post']->metadata, 'manager.attempts.text', 0);
                $summary['image_ai_calls'] += (int) data_get($result['post']->metadata, 'manager.attempts.image', 0);
            } else {
                $summary['blocked'][(string) $locationId] = $result['reason'];
            }
        }

        return $summary;
    }

    /**
     * Workspace briefing for the Google Content Manager widget.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function briefFor(Tenant $tenant, User $user, array $locationIds): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get();

        $needingContent = 0;
        $readyManagerPosts = collect();
        $imageFailedPosts = collect();
        $publishFailures = collect();
        $needsInfo = collect();

        foreach ($locations as $location) {
            $decision = $this->needsContent($location);

            if ($decision['needed']) {
                $needingContent++;
            }

            $managerPosts = LocationSeoSuggestion::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('metadata->manager->prepared_by', self::MANAGER_TAG)
                ->get(['id', 'location_id', 'publish_status', 'title', 'suggested_post_text', 'generated_image_path', 'metadata']);

            foreach ($managerPosts as $post) {
                $manager = $post->metadata['manager'] ?? [];
                $textReady = filled($post->suggested_post_text);
                $imageReady = filled($post->generated_image_path);

                if ($post->publish_status === BundleGooglePostPublisher::STATUS_READY) {
                    $readyManagerPosts->push($post);
                } elseif ($post->publish_status === BundleGooglePostPublisher::STATUS_DRAFT) {
                    if ($textReady && ! $imageReady) {
                        $imageFailedPosts->push($post);
                    } elseif (! $textReady) {
                        $needsInfo->push($post);
                    }
                } elseif (in_array($post->publish_status, [
                    BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION,
                    BundleGooglePostPublisher::STATUS_REJECTED,
                    BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE,
                ], true)) {
                    $publishFailures->push($post);
                }
            }
        }

        $found = [];
        if ($needingContent > 0) {
            $found[] = [
                'key' => 'locations_need_content',
                'text' => trans_choice('{1} 1 location needs fresh Google content.|[2,*] :count locations need fresh Google content.', $needingContent, ['count' => $needingContent]),
                'tone' => 'warning',
            ];
        }

        if ($readyManagerPosts->isNotEmpty()) {
            $found[] = [
                'key' => 'prepared_posts',
                'text' => trans_choice('{1} 1 prepared post is ready for review.|[2,*] :count prepared posts are ready for review.', $readyManagerPosts->count(), ['count' => $readyManagerPosts->count()]),
                'tone' => 'positive',
            ];
        } elseif ($needingContent === 0 && $imageFailedPosts->isEmpty() && $publishFailures->isEmpty()) {
            $found[] = [
                'key' => 'all_current',
                'text' => __('All locations have current or queued content.'),
                'tone' => 'positive',
            ];
        }

        $prepared = [];
        if ($readyManagerPosts->isNotEmpty()) {
            $prepared[] = [
                'label' => trans_choice('{1} post prepared|[2,*] posts prepared', $readyManagerPosts->count()),
                'value' => $readyManagerPosts->count(),
                'period' => __('ready for review'),
            ];
        }

        if ($imageFailedPosts->isNotEmpty()) {
            $prepared[] = [
                'label' => trans_choice('{1} post copy-ready, image needs retry|[2,*] posts copy-ready, image needs retry', $imageFailedPosts->count()),
                'value' => $imageFailedPosts->count(),
                'period' => __('prepared'),
            ];
        }

        $needsYou = [];
        if ($readyManagerPosts->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'review_prepared_posts',
                'title' => trans_choice('{1} 1 prepared post is ready for review|[2,*] :count prepared posts are ready for review', $readyManagerPosts->count(), ['count' => $readyManagerPosts->count()]),
                'count' => $readyManagerPosts->count(),
                'detail' => __('Review the copy and image, then publish when ready.'),
                'link' => 'google_posts',
                'tone' => 'warning',
            ];
        }

        if ($imageFailedPosts->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'image_needs_retry',
                'title' => __(':count posts have copy ready, image needs attention', ['count' => $imageFailedPosts->count()]),
                'count' => $imageFailedPosts->count(),
                'detail' => __('Open the draft and generate or upload an image.'),
                'link' => 'google_posts',
                'tone' => 'warning',
            ];
        }

        if ($publishFailures->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'publish_failure',
                'title' => __(':count post needs attention after publishing', ['count' => $publishFailures->count()]),
                'count' => $publishFailures->count(),
                'detail' => __('Check the post status in Google Posts.'),
                'link' => 'google_posts',
                'tone' => 'danger',
            ];
        }

        $needsYou = array_slice($needsYou, 0, 5);

        return [
            'found' => $found,
            'prepared' => $prepared,
            'needs_you' => $needsYou,
            'next' => [
                __("I'll keep watching your posting cadence and prepare the next post when a location needs fresh content."),
            ],
            'metrics' => [
                'locations_total' => $locations->count(),
                'locations_needing_content' => $needingContent,
                'manager_posts_ready' => $readyManagerPosts->count(),
                'manager_posts_copy_ready_image_failed' => $imageFailedPosts->count(),
                'manager_posts_publish_failures' => $publishFailures->count(),
            ],
            'empty' => $locations->isEmpty(),
        ];
    }

    private function prepareForLocationLocked(Location $location, bool $allowAi): array
    {
        $decision = $this->needsContent($location);

        if (! $decision['needed']) {
            return ['status' => 'skipped', 'reason' => $decision['reason'], 'post' => null];
        }

        $candidate = $this->bestCandidate($location);

        if ($candidate === null) {
            return ['status' => 'blocked', 'reason' => 'no_safe_content_candidate', 'post' => null];
        }

        $post = LocationSeoSuggestion::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => $candidate->priority ?? 'medium',
            'status' => 'suggested',
            'title' => Str::limit((string) ($candidate->title ?: $location->name.' — Google update'), 120),
            'summary' => 'Automatically prepared by Greplio Content Manager from a grounded content suggestion.',
            'post_type' => 'update',
            'language_code' => $candidate->language_code
                ?: GooglePostResource::defaultLanguageCode((int) $location->id),
            'post_source' => $this->postSourceFor($candidate->suggestion_type),
            'post_source_record_id' => $candidate->id,
            'generated_at' => now(),
            'ai_provider' => 'content_manager_v1',
            'ai_model' => null,
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
            'reason' => $decision['reason'].($decision['days_since_latest'] !== null ? ' ('.$decision['days_since_latest'].' days) ' : ' ').$candidate->reason,
            'evidence' => $candidate->evidence,
            'metadata' => [
                'manager' => [
                    'prepared_by' => self::MANAGER_TAG,
                    'source_id' => $candidate->id,
                    'source_type' => $candidate->suggestion_type,
                    'source_title' => $candidate->title,
                    'cadence_status' => $decision['cadence_status'],
                    'cadence_days' => $decision['days_since_latest'],
                    'why' => 'cadence_stale',
                    'selected_reason' => 'top ready curated content suggestion',
                    'text_state' => 'pending',
                    'image_state' => 'pending',
                    'attempts' => ['text' => 0, 'image' => 0],
                ],
            ],
        ]);

        if ($allowAi) {
            $this->generateTextOnce($post);
            $this->generateImageOnce($post);
            $this->refreshPublishStatus($post);
        }

        return ['status' => 'created', 'reason' => 'manager_draft_created', 'post' => $post->refresh()];
    }

    private function generateTextOnce(LocationSeoSuggestion $post): void
    {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $attempts = (int) data_get($manager, 'attempts.text', 0);

        if (filled($post->suggested_post_text) || $attempts >= self::MAX_RETRY_ATTEMPTS) {
            return;
        }

        try {
            $result = $this->textGenerator->generate($post->refresh());
            $post->forceFill([
                'suggested_post_text' => $result['post_text'],
                'cta_type' => filled($result['cta_type']) ? $result['cta_type'] : $post->cta_type,
                'cta_url' => filled($result['cta_url']) ? $result['cta_url'] : $post->cta_url,
                'language_code' => filled($result['language_code']) ? $result['language_code'] : $post->language_code,
            ]);
            $manager['text_state'] = 'ready';
        } catch (Throwable $exception) {
            $manager['text_state'] = 'failed';
            $manager['text_failure'] = $this->safeFailureReason($exception);
        } finally {
            $manager['attempts']['text'] = $attempts + 1;
            $metadata['manager'] = $manager;
            $post->forceFill(['metadata' => $metadata])->save();
        }
    }

    private function generateImageOnce(LocationSeoSuggestion $post): void
    {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
        $attempts = (int) data_get($manager, 'attempts.image', 0);

        if (filled($post->generated_image_path) || filled($post->post_image_url) || $attempts >= self::MAX_RETRY_ATTEMPTS) {
            return;
        }

        try {
            $result = $this->imageGenerator->generate($post->refresh());
            $post->forceFill([
                'generated_image_path' => $result['path'],
                'post_image_alt' => $post->post_image_alt
                    ?: GooglePostResource::autoAltText($post->toArray()),
            ]);
            $manager['image_state'] = 'ready';
        } catch (Throwable $exception) {
            $manager['image_state'] = 'failed';
            $manager['image_failure'] = $this->safeFailureReason($exception);
        } finally {
            $manager['attempts']['image'] = $attempts + 1;
            $metadata['manager'] = $manager;
            $post->forceFill(['metadata' => $metadata])->save();
        }
    }

    private function refreshPublishStatus(LocationSeoSuggestion $post): void
    {
        $copyReady = filled($post->suggested_post_text);
        $imageReady = filled($post->generated_image_path) || filled($post->post_image_url);

        if ($copyReady && $imageReady) {
            $post->forceFill(['publish_status' => BundleGooglePostPublisher::STATUS_READY])->save();
        }
    }

    private function safeFailureReason(Throwable $exception): string
    {
        return Str::limit((string) $exception->getMessage(), 120);
    }

    private function postSourceFor(string $suggestionType): string
    {
        return match ($suggestionType) {
            'review_driven_content' => 'review_driven',
            'local_event_content', 'event' => 'local_event',
            'offer' => 'offer',
            default => 'profile_opportunity',
        };
    }

    private function hasVerifiedDestination(Location $location): bool
    {
        try {
            $this->destinationResolver->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{needed: bool, reason: string, cadence_status: string, days_since_latest: ?int, ready_drafts: int, scheduled_posts: int, active_manager_draft: bool, has_destination: bool, has_candidate: bool}
     */
    private function decision(
        bool $needed,
        string $reason,
        string $cadenceStatus,
        ?int $daysSinceLatest,
        int $readyDrafts,
        int $scheduledPosts,
        bool $activeManagerDraft,
        bool $hasDestination,
        bool $hasCandidate,
    ): array {
        return [
            'needed' => $needed,
            'reason' => $reason,
            'cadence_status' => $cadenceStatus,
            'days_since_latest' => $daysSinceLatest,
            'ready_drafts' => $readyDrafts,
            'scheduled_posts' => $scheduledPosts,
            'active_manager_draft' => $activeManagerDraft,
            'has_destination' => $hasDestination,
            'has_candidate' => $hasCandidate,
        ];
    }
}
