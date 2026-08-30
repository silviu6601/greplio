<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Google Content Manager — STEP 3A DECISION LAYER.
 *
 * This service ONLY decides (deterministic, no LLM):
 *   1. CONTENT NEED — does the business need fresh Google content now?
 *   2. PREPARATION READINESS — can Greplio safely prepare a local draft?
 *   3. PUBLISH READINESS — can Greplio publish to Google right now?
 *   4. which existing grounded content candidate is the best next input,
 *   5. what to expose in the manager UI.
 *
 * It does NOT generate copy, does NOT generate images, does NOT call
 * OpenAI/DeepSeek/GreplioAiRouter, does NOT write to providers, and does NOT
 * create drafts. Step 3B (background copy preparation) and 3C (image
 * preparation) are FUTURE.
 *
 * Three separate questions (Step 3A.1):
 * - CONTENT NEED depends ONLY on content state: posting cadence,
 *   provider-confirmed publication history, ready drafts, scheduled posts,
 *   and submitted/publishing/waiting posts. It never depends on the Google
 *   connection.
 * - PREPARATION READINESS adds: safe grounded candidate, active location,
 *   reliable cadence data, and no existing queued work. A verified Google
 *   destination is NOT required to prepare a local draft (the existing
 *   composer saves drafts without a destination; publishing is the only
 *   destination-gated step).
 * - PUBLISH READINESS adds the verified exact Google destination and stays
 *   independent: a missing connection blocks publication, never local
 *   preparation.
 */
class GoogleContentManagerDecisionService
{
    public const STATE_CURRENT = 'current';

    public const STATE_NEEDS_CONTENT = 'needs_content';

    public const STATE_NEEDS_CONNECTION = 'needs_connection';

    public const STATE_BLOCKED = 'blocked';

    public const STATE_UNKNOWN = 'unknown';

    public const CONTENT_NEEDED_YES = 'yes';

    public const CONTENT_NEEDED_NO = 'no';

    public const CONTENT_NEEDED_UNKNOWN = 'unknown';

    public const PREPARATION_BLOCKER_LOCATION_NOT_ACTIVE = 'location_not_active';

    public const PREPARATION_BLOCKER_NO_CADENCE_DATA = 'no_cadence_data';

    public const PREPARATION_BLOCKER_NO_SAFE_CANDIDATE = 'no_safe_content_candidate';

    public const PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED = 'GOOGLE_CONNECTION_REQUIRED';

    /**
     * Publish states that mean "the location already has content queued".
     */
    private const CONTENT_QUEUED_STATUSES = [
        BundleGooglePostPublisher::STATUS_READY,
        BundleGooglePostPublisher::STATUS_SCHEDULED,
        BundleGooglePostPublisher::STATUS_SUBMITTED,
        BundleGooglePostPublisher::STATUS_PUBLISHING,
        BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
    ];

    /**
     * Publish states that suppress new work but are neither "ready" nor
     * "scheduled" specifically (kept for traceability).
     */
    private const CONTENT_QUEUED_OTHER_STATUSES = [
        BundleGooglePostPublisher::STATUS_SUBMITTED,
        BundleGooglePostPublisher::STATUS_PUBLISHING,
        BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
    ];

    /**
     * Safe evergreen suggestion types the manager recommends automatically.
     */
    private const SAFE_CONTENT_TYPES = [
        'google_post',
        'review_driven_content',
    ];

    public function __construct(
        private readonly LocationSeoSuggestionQueueService $suggestionQueue,
        private readonly LocationSocialDestinationResolver $destinationResolver,
        private readonly GoogleContentManagerAutomationGate $automationGate,
    ) {}

    /**
     * Deterministic per-location content decision.
     *
     * @return array{
     *     state: string,
     *     content_needed: string,
     *     safe_candidate_available: bool,
     *     can_prepare_post: bool,
     *     can_publish_now: bool,
     *     preparation_blocker: ?string,
     *     publish_blocker: ?string,
     *     latest_confirmed_post_at: ?string,
     *     days_since_latest_confirmed_post: ?int,
     *     ready_draft_exists: bool,
     *     scheduled_post_exists: bool,
     *     reason: string,
     *     cadence_status: string,
     *     days_since_latest: ?int,
     *     ready_drafts: int<0, max>,
     *     scheduled_posts: int<0, max>,
     *     has_destination: bool,
     *     has_candidate: bool,
     *     candidate_selection_reason: ?string,
     *     best_candidate: ?array{id: int<0, max>, title: string, suggestion_type: string, requires_verification: bool}
     * }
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

        $readyDrafts = $this->countPosts($location, [BundleGooglePostPublisher::STATUS_READY]);
        $scheduledPosts = $this->countPosts($location, [BundleGooglePostPublisher::STATUS_SCHEDULED]);
        $queuedOther = $this->countPosts($location, self::CONTENT_QUEUED_OTHER_STATUSES);
        $hasDestination = $this->hasVerifiedDestination($location);
        [$candidate, $candidateReason] = $this->bestCandidateWithReason($location);
        $hasCandidate = $candidate !== null;
        $latestConfirmed = $this->latestConfirmedPost($location);
        $daysSinceConfirmed = filled($latestConfirmed?->provider_confirmed_at)
            ? max(0, (int) Carbon::parse($latestConfirmed->provider_confirmed_at)->diffInDays(now(), false))
            : null;

        $base = [
            'cadence_status' => $cadenceStatus,
            'days_since_latest' => $daysSinceLatest,
            'ready_drafts' => $readyDrafts,
            'scheduled_posts' => $scheduledPosts,
            'has_destination' => $hasDestination,
            'has_candidate' => $hasCandidate,
            'candidate_selection_reason' => $candidateReason,
            'best_candidate' => $candidate === null ? null : [
                'id' => (int) $candidate->id,
                'title' => (string) $candidate->title,
                'suggestion_type' => (string) $candidate->suggestion_type,
                'requires_verification' => $this->suggestionQueue->requiresVerification($candidate),
            ],
            'latest_confirmed_post_at' => filled($latestConfirmed?->provider_confirmed_at)
                ? Carbon::parse($latestConfirmed->provider_confirmed_at)->toDateTimeString()
                : null,
            'days_since_latest_confirmed_post' => $daysSinceConfirmed,
            'ready_draft_exists' => $readyDrafts > 0,
            'scheduled_post_exists' => $scheduledPosts > 0,
        ];

        if ($location->status !== LocationStatus::ACTIVE) {
            return $this->decision(
                self::STATE_BLOCKED,
                self::CONTENT_NEEDED_NO,
                self::PREPARATION_BLOCKER_LOCATION_NOT_ACTIVE,
                null,
                'location_not_active',
                $base,
            );
        }

        if ($noSnapshot) {
            return $this->decision(
                self::STATE_UNKNOWN,
                self::CONTENT_NEEDED_UNKNOWN,
                self::PREPARATION_BLOCKER_NO_CADENCE_DATA,
                null,
                'no_cadence_data',
                $base,
            );
        }

        if ($cadenceStatus === 'current') {
            return $this->decision(self::STATE_CURRENT, self::CONTENT_NEEDED_NO, null, null, 'cadence_current', $base);
        }

        if ($readyDrafts > 0) {
            return $this->decision(self::STATE_CURRENT, self::CONTENT_NEEDED_NO, null, null, 'ready_draft_exists', $base);
        }

        if ($scheduledPosts > 0) {
            return $this->decision(self::STATE_CURRENT, self::CONTENT_NEEDED_NO, null, null, 'scheduled_post_exists', $base);
        }

        if ($queuedOther > 0) {
            return $this->decision(self::STATE_CURRENT, self::CONTENT_NEEDED_NO, null, null, 'content_queued', $base);
        }

        if ($this->hasManagerPreparedDraft($location)) {
            return $this->decision(self::STATE_CURRENT, self::CONTENT_NEEDED_NO, null, null, 'manager_draft_exists', $base);
        }

        if (! $hasCandidate) {
            return $this->decision(
                self::STATE_BLOCKED,
                self::CONTENT_NEEDED_YES,
                self::PREPARATION_BLOCKER_NO_SAFE_CANDIDATE,
                null,
                'cadence_stale',
                $base,
            );
        }

        if ($hasDestination) {
            return $this->decision(self::STATE_NEEDS_CONTENT, self::CONTENT_NEEDED_YES, null, null, 'cadence_stale', $base);
        }

        return $this->decision(
            self::STATE_NEEDS_CONNECTION,
            self::CONTENT_NEEDED_YES,
            null,
            self::PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED,
            'cadence_stale',
            $base,
        );
    }

    /**
     * Best existing grounded content candidate for a location, or null.
     *
     * Reuses the curated content queue: fresh (<=60 days), deduplicated,
     * ready-now preferred, safe evergreen fallback, and sources already
     * consumed by active/published posts are excluded by the queue service.
     */
    public function bestCandidate(Location $location): ?LocationSeoSuggestion
    {
        return $this->bestCandidateWithReason($location)[0];
    }

    /**
     * Best candidate plus the deterministic selection reason
     * (ready_now vs safe_evergreen fallback).
     *
     * @return array{0: ?LocationSeoSuggestion, 1: ?string}
     */
    public function bestCandidateWithReason(Location $location): array
    {
        $queue = $this->suggestionQueue->contentQueue(
            (int) $location->tenant_id,
            (int) $location->id,
        );

        $readyNow = $queue->first(fn (LocationSeoSuggestion $suggestion): bool => ! $this->suggestionQueue->requiresVerification($suggestion));

        if ($readyNow !== null) {
            return [$readyNow, 'ready_now'];
        }

        $evergreen = $queue->first(fn (LocationSeoSuggestion $suggestion): bool => in_array($suggestion->suggestion_type, self::SAFE_CONTENT_TYPES, true));

        return [$evergreen, $evergreen === null ? null : 'safe_evergreen'];
    }

    /**
     * All per-location decisions, ordered for the manager:
     * content-needed first (never-posted first, then longest cadence gap),
     * then unknown, then remaining locations by name.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location: Location, decision: array<string, mixed>}>
     */
    public function decisionsForLocations(Tenant $tenant, array $locationIds): Collection
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->get();

        $rows = $locations
            ->map(fn (Location $location): array => $this->decisionRow($location))
            ->values();

        return $rows->sort(function (array $a, array $b): int {
            $needA = $a['decision']['content_needed'] === self::CONTENT_NEEDED_YES;
            $needB = $b['decision']['content_needed'] === self::CONTENT_NEEDED_YES;

            if ($needA !== $needB) {
                return $needA ? -1 : 1;
            }

            if ($needA) {
                $priority = $this->needPriority($a['decision']) <=> $this->needPriority($b['decision']);

                if ($priority !== 0) {
                    return $priority;
                }

                return strcmp((string) $a['location']->name, (string) $b['location']->name);
            }

            $unknownA = $a['decision']['content_needed'] === self::CONTENT_NEEDED_UNKNOWN;
            $unknownB = $b['decision']['content_needed'] === self::CONTENT_NEEDED_UNKNOWN;

            if ($unknownA !== $unknownB) {
                return $unknownA ? -1 : 1;
            }

            return strcmp((string) $a['location']->name, (string) $b['location']->name);
        })->values();
    }

    /**
     * @return array{location: Location, decision: array<string, mixed>}
     */
    private function decisionRow(Location $location): array
    {
        return [
            'location' => $location,
            'decision' => $this->needsContent($location),
        ];
    }

    /**
     * Workspace briefing for the Google Content Manager widget (Step 3A.1).
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function briefFor(Tenant $tenant, User $user, array $locationIds): array
    {
        $rows = $this->decisionsForLocations($tenant, $locationIds);
        $automationEnabled = $this->automationGate->isEnabledForTenant($tenant);
        $needing = $rows->filter(fn (array $row): bool => $row['decision']['content_needed'] === self::CONTENT_NEEDED_YES);
        $current = $rows->filter(fn (array $row): bool => $row['decision']['state'] === self::STATE_CURRENT);
        $unknown = $rows->filter(fn (array $row): bool => $row['decision']['state'] === self::STATE_UNKNOWN);
        $needsConnection = $rows->filter(fn (array $row): bool => $row['decision']['state'] === self::STATE_NEEDS_CONNECTION);
        $blocked = $rows->filter(fn (array $row): bool => $row['decision']['state'] === self::STATE_BLOCKED);
        $blockedNoSafeContent = $blocked->filter(fn (array $row): bool => $row['decision']['preparation_blocker'] === self::PREPARATION_BLOCKER_NO_SAFE_CANDIDATE);
        $preparedPosts = $this->managerPreparedPosts($tenant, $locationIds);
        $preparedLocations = $this->locationsById($rows, $tenant, $locationIds);
        $preparedConnectionCount = $preparedPosts
            ->map(fn (LocationSeoSuggestion $post): int => (int) $post->location_id)
            ->unique()
            ->filter(fn (int $locationId): bool => ($preparedLocations[$locationId] ?? null) !== null
                && ! $this->hasVerifiedDestinationFor($preparedLocations[$locationId]))
            ->count();

        $found = [];
        if ($needing->isEmpty()) {
            $found[] = [
                'key' => 'all_current',
                'text' => __('All locations have current or queued Google content.'),
                'tone' => 'positive',
            ];
        } else {
            $found[] = [
                'key' => 'locations_current',
                'text' => trans_choice('{1} 1 location is current.|[2,*] :count locations are current.', $current->count(), ['count' => $current->count()]),
                'tone' => 'positive',
            ];
            $found[] = [
                'key' => 'locations_need_content',
                'text' => trans_choice('{1} 1 location needs fresh Google content.|[2,*] :count locations need fresh Google content.', $needing->count(), ['count' => $needing->count()]),
                'tone' => 'warning',
            ];
        }

        if ($preparedPosts->isNotEmpty()) {
            $withImages = $preparedPosts->every(fn (LocationSeoSuggestion $post): bool => $this->hasImage($post));
            $found[] = [
                'key' => 'prepared_posts',
                'text' => $withImages
                    ? trans_choice('{1} 1 Google post with an image is ready for review.|[2,*] :count Google posts with images are ready for review.', $preparedPosts->count(), ['count' => $preparedPosts->count()])
                    : trans_choice('{1} 1 Google post is ready for review.|[2,*] :count Google posts are ready for review.', $preparedPosts->count(), ['count' => $preparedPosts->count()]),
                'tone' => 'positive',
            ];
        }

        if ($unknown->isNotEmpty()) {
            $found[] = [
                'key' => 'unknown_locations',
                'text' => trans_choice('{1} 1 location has no reliable posting data yet.|[2,*] :count locations have no reliable posting data yet.', $unknown->count(), ['count' => $unknown->count()]),
                'tone' => 'info',
            ];
        }

        $bestNextContent = $needing
            ->filter(fn (array $row): bool => $row['decision']['can_prepare_post'] === true)
            ->map(function (array $row): array {
                $location = $row['location'];
                $candidate = $row['decision']['best_candidate'];

                return [
                    'location_id' => (int) $location->id,
                    'location_name' => (string) $location->name,
                    'candidate_id' => $candidate['id'] ?? null,
                    'candidate_title' => $candidate['title'] ?? null,
                    'candidate_type' => $candidate['suggestion_type'] ?? null,
                    'reason' => $this->customerReason($row['decision']),
                    'why_selected' => __('Current, location-compatible, unused content idea.'),
                    'connection_required' => $row['decision']['can_publish_now'] !== true,
                ];
            })
            ->take(3)
            ->values()
            ->all();

        $needsYou = [];
        if ($preparedPosts->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'review_prepared_posts',
                'title' => trans_choice('{1} Review the prepared post|[2,*] Review the prepared posts', $preparedPosts->count(), ['count' => $preparedPosts->count()]),
                'count' => $preparedPosts->count(),
                'detail' => __('Prepared by Greplio — review the copy before adding an image or publishing.'),
                'tone' => 'warning',
            ];
        }

        if ($needsConnection->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'connection_required',
                'title' => __('Google connection is required before these posts can be published'),
                'count' => $needsConnection->count(),
                'detail' => __('Greplio can prepare the content locally first. Connect Google to publish.'),
                'tone' => 'warning',
            ];
        }

        if ($preparedConnectionCount > 0) {
            $needsYou[] = [
                'key' => 'connection_required',
                'title' => __('Google connection is required before publication'),
                'count' => $preparedConnectionCount,
                'detail' => __('The prepared posts can be published once Google is connected.'),
                'tone' => 'info',
            ];
        }

        if ($blockedNoSafeContent->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'blocked_no_safe_content',
                'title' => trans_choice('{1} 1 location needs a content idea|[2,*] :count locations need a content idea', $blockedNoSafeContent->count(), ['count' => $blockedNoSafeContent->count()]),
                'count' => $blockedNoSafeContent->count(),
                'detail' => __('Add an idea or refresh suggestions so Greplio can recommend content.'),
                'tone' => 'info',
            ];
        }

        $next = [];
        if ($preparedPosts->isNotEmpty()) {
            $next[] = __('Review the prepared posts — Greplio never publishes automatically.');
        }
        if ($needsConnection->isNotEmpty() || $preparedConnectionCount > 0) {
            $next[] = __('The posts can be published once Google is connected.');
        }
        if ($automationEnabled) {
            $next[] = __('Greplio checks your locations automatically and prepares the next grounded Google post when one is needed.');
        }
        if ($next === []) {
            $next[] = __('Greplio will keep monitoring posting cadence and recommend the next content idea when a location needs it.');
        }

        return [
            'found' => $found,
            'prepared_posts' => $preparedPosts
                ->map(fn (LocationSeoSuggestion $post): array => [
                    'id' => (int) $post->id,
                    'location_id' => (int) $post->location_id,
                    'location_name' => (string) ($preparedLocations[(int) $post->location_id]?->name ?? ''),
                    'title' => (string) $post->title,
                    'language' => (string) ($post->language_code ?: ''),
                    'status' => (string) $post->publish_status,
                    'has_image' => $this->hasImage($post),
                ])
                ->values()
                ->all(),
            'best_next_content' => $bestNextContent,
            'needs_you' => array_slice($needsYou, 0, 5),
            'next' => $next,
            'metrics' => [
                'locations_total' => $rows->count(),
                'locations_current' => $current->count(),
                'locations_needing_content' => $needing->count(),
                'locations_needs_connection' => $needsConnection->count(),
                'locations_blocked' => $blocked->count(),
                'locations_blocked_no_safe_content' => $blockedNoSafeContent->count(),
                'locations_unknown' => $unknown->count(),
                'prepared_posts' => $preparedPosts->count(),
            ],
            'decisions' => $rows
                ->map(fn (array $row): array => $this->publicDecision($row['location'], $row['decision']))
                ->values()
                ->all(),
            'empty' => $rows->isEmpty(),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, LocationSeoSuggestion>
     */
    private function managerPreparedPosts(Tenant $tenant, array $locationIds): Collection
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
            ])
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->orderByDesc('id')
            ->get(['id', 'location_id', 'title', 'language_code', 'publish_status', 'generated_image_path', 'post_image_url', 'post_image_path']);
    }

    private function hasImage(LocationSeoSuggestion $post): bool
    {
        return filled($post->generated_image_path)
            || filled($post->post_image_url)
            || filled($post->post_image_path)
            || $post->getMedia('post_image')->count() > 0;
    }

    /**
     * @param  Collection<int, array{location: Location, decision: array<string, mixed>}>  $rows
     * @param  array<int, int>  $locationIds
     * @return array<int, Location>
     */
    private function locationsById(Collection $rows, Tenant $tenant, array $locationIds): array
    {
        $fromRows = $rows
            ->mapWithKeys(fn (array $row): array => [(int) $row['location']->id => $row['location']])
            ->all();

        $missing = array_values(array_filter(
            $locationIds,
            fn (int $id): bool => ! isset($fromRows[$id]),
        ));

        if ($missing !== []) {
            $fetched = Location::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('id', $missing)
                ->get()
                ->mapWithKeys(fn (Location $location): array => [(int) $location->id => $location])
                ->all();
            $fromRows = $fromRows + $fetched;
        }

        return $fromRows;
    }

    /**
     * @param  array<int, int>  $statuses
     */
    private function countPosts(Location $location, array $statuses): int
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', $statuses)
            ->count();
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function needPriority(array $decision): int
    {
        // Never posted = highest priority; otherwise the longest gap wins.
        if ($decision['cadence_status'] === 'no_google_posts') {
            return 0;
        }

        return 1000 - (int) ($decision['days_since_latest'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function customerReason(array $decision): string
    {
        return match ($decision['cadence_status']) {
            'no_google_posts' => __('No Google post has been published yet.'),
            'no_recent_google_post' => __('No Google post in the current cadence window.'),
            default => __('Posting cadence needs fresh content.'),
        };
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function publicDecision(Location $location, array $decision): array
    {
        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'state' => $decision['state'],
            'content_needed' => $decision['content_needed'],
            'safe_candidate_available' => $decision['safe_candidate_available'],
            'can_prepare_post' => $decision['can_prepare_post'],
            'can_publish_now' => $decision['can_publish_now'],
            'preparation_blocker' => $decision['preparation_blocker'],
            'publish_blocker' => $decision['publish_blocker'],
            'reason' => $decision['reason'],
            'cadence_status' => $decision['cadence_status'],
            'days_since_latest' => $decision['days_since_latest'],
            'latest_confirmed_post_at' => $decision['latest_confirmed_post_at'],
            'days_since_latest_confirmed_post' => $decision['days_since_latest_confirmed_post'],
            'ready_draft_exists' => $decision['ready_draft_exists'],
            'scheduled_post_exists' => $decision['scheduled_post_exists'],
            'ready_drafts' => $decision['ready_drafts'],
            'scheduled_posts' => $decision['scheduled_posts'],
            'best_candidate' => $decision['best_candidate'],
            'candidate_selection_reason' => $decision['candidate_selection_reason'],
        ];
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
     * Public destination-readiness helper used by the preparation layer and
     * manager widgets to separate publish readiness from content need.
     */
    public function hasVerifiedDestinationFor(Location $location): bool
    {
        return $this->hasVerifiedDestination($location);
    }

    /**
     * One active manager-prepared draft covers the content gap for this
     * phase: no duplicate automatic work per location.
     */
    private function hasManagerPreparedDraft(Location $location): bool
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
            ])
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->exists();
    }

    private function latestConfirmedPost(Location $location): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_PUBLISHED)
            ->whereNotNull('provider_confirmed_at')
            ->latest('provider_confirmed_at')
            ->first(['id', 'title', 'provider_confirmed_at']);
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function decision(
        string $state,
        string $contentNeeded,
        ?string $preparationBlocker,
        ?string $publishBlocker,
        string $reason,
        array $base,
    ): array {
        $canPrepare = $contentNeeded === self::CONTENT_NEEDED_YES
            && $preparationBlocker === null
            && $base['has_candidate'];

        return array_merge($base, [
            'state' => $state,
            'content_needed' => $contentNeeded,
            'safe_candidate_available' => $base['has_candidate'],
            'can_prepare_post' => $canPrepare,
            'can_publish_now' => $canPrepare && $base['has_destination'],
            'preparation_blocker' => $preparationBlocker,
            'publish_blocker' => $publishBlocker,
            'reason' => $reason,
        ]);
    }
}
