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
use Illuminate\Support\Collection;
use Throwable;

/**
 * Google Content Manager — STEP 3A DECISION LAYER.
 *
 * This service ONLY decides:
 *   1. which accessible locations currently need fresh Google content,
 *   2. why (deterministic cadence semantics, no LLM),
 *   3. which existing grounded content candidate is the best next input,
 *   4. what to expose in the manager UI.
 *
 * It does NOT generate copy, does NOT generate images, does NOT call
 * OpenAI, does NOT write to providers, and does NOT create drafts. Step 3B
 * (background copy preparation) and 3C (image preparation) are FUTURE.
 *
 * The decision is derived from canonical current records only:
 * - cadence: LocationSeoSnapshot (posts_count / latest_post_at) using the
 *   same 45-day threshold as GoogleProfileHealthService;
 * - suppression: an existing ready draft or scheduled post covers the need;
 * - candidate: the curated content queue (fresh, deduplicated, and excludes
 *   used/consumed/dismissed sources).
 */
class GoogleContentManagerDecisionService
{
    public const STATE_CURRENT = 'current';

    public const STATE_NEEDS_CONTENT = 'needs_content';

    public const STATE_BLOCKED = 'blocked';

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
     * Safe evergreen suggestion types the manager recommends automatically.
     */
    private const SAFE_CONTENT_TYPES = [
        'google_post',
        'review_driven_content',
    ];

    public function __construct(
        private readonly LocationSeoSuggestionQueueService $suggestionQueue,
        private readonly LocationSocialDestinationResolver $destinationResolver,
    ) {}

    /**
     * Deterministic per-location content decision.
     *
     * @return array{
     *     state: string,
     *     content_needed: bool,
     *     reason: string,
     *     cadence_status: string,
     *     days_since_latest: ?int,
     *     ready_drafts: int<0, max>,
     *     scheduled_posts: int<0, max>,
     *     has_destination: bool,
     *     has_candidate: bool,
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
        $hasDestination = $this->hasVerifiedDestination($location);
        $candidate = $this->bestCandidate($location);
        $hasCandidate = $candidate !== null;

        $base = [
            'cadence_status' => $cadenceStatus,
            'days_since_latest' => $daysSinceLatest,
            'ready_drafts' => $readyDrafts,
            'scheduled_posts' => $scheduledPosts,
            'has_destination' => $hasDestination,
            'has_candidate' => $hasCandidate,
            'best_candidate' => $candidate === null ? null : [
                'id' => (int) $candidate->id,
                'title' => (string) $candidate->title,
                'suggestion_type' => (string) $candidate->suggestion_type,
                'requires_verification' => $this->suggestionQueue->requiresVerification($candidate),
            ],
        ];

        if ($location->status !== LocationStatus::ACTIVE) {
            return $this->decision(self::STATE_BLOCKED, false, 'location_not_active', $base);
        }

        if ($noSnapshot) {
            return $this->decision(self::STATE_BLOCKED, false, 'no_cadence_data', $base);
        }

        if ($cadenceStatus === 'current') {
            return $this->decision(self::STATE_CURRENT, false, 'cadence_current', $base);
        }

        if ($readyDrafts > 0) {
            return $this->decision(self::STATE_CURRENT, false, 'ready_draft_exists', $base);
        }

        if ($scheduledPosts > 0) {
            return $this->decision(self::STATE_CURRENT, false, 'scheduled_post_exists', $base);
        }

        if (! $hasDestination) {
            return $this->decision(self::STATE_BLOCKED, false, 'no_verified_destination', $base);
        }

        if (! $hasCandidate) {
            return $this->decision(self::STATE_BLOCKED, false, 'no_safe_content_candidate', $base);
        }

        return $this->decision(self::STATE_NEEDS_CONTENT, true, 'cadence_stale', $base);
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
     * All per-location decisions, ordered for the manager:
     * never-posted first, then longest cadence gap, then candidate strength.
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
            $needA = $a['decision']['state'] === self::STATE_NEEDS_CONTENT;
            $needB = $b['decision']['state'] === self::STATE_NEEDS_CONTENT;

            if ($needA !== $needB) {
                return $needA ? -1 : 1;
            }

            if ($needA) {
                return $this->needPriority($a['decision']) <=> $this->needPriority($b['decision']);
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
     * Workspace briefing for the Google Content Manager widget (Step 3A).
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function briefFor(Tenant $tenant, User $user, array $locationIds): array
    {
        $rows = $this->decisionsForLocations($tenant, $locationIds);
        $needing = $rows->filter(fn (array $row): bool => $row['decision']['state'] === self::STATE_NEEDS_CONTENT);
        $blocked = $rows->filter(fn (array $row): bool => $row['decision']['state'] === self::STATE_BLOCKED);

        $found = [];
        if ($needing->isNotEmpty()) {
            $found[] = [
                'key' => 'locations_need_content',
                'text' => trans_choice('{1} 1 location needs fresh Google content.|[2,*] :count locations need fresh Google content.', $needing->count(), ['count' => $needing->count()]),
                'tone' => 'warning',
            ];
        } else {
            $found[] = [
                'key' => 'all_current',
                'text' => __('All locations have current or queued Google content.'),
                'tone' => 'positive',
            ];
        }

        if ($blocked->isNotEmpty()) {
            $found[] = [
                'key' => 'blocked_locations',
                'text' => trans_choice('{1} 1 location has a content gap but no safe next step yet.|[2,*] :count locations have a content gap but no safe next step yet.', $blocked->count(), ['count' => $blocked->count()]),
                'tone' => 'info',
            ];
        }

        $bestNextContent = $needing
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
                ];
            })
            ->take(3)
            ->values()
            ->all();

        $needsYou = [];
        if ($needing->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'create_from_suggestion',
                'title' => trans_choice('{1} Create the post for 1 location|[2,*] Create the posts for :count locations', $needing->count(), ['count' => $needing->count()]),
                'count' => $needing->count(),
                'detail' => __('Open the suggested content idea in the existing Google Posts flow.'),
                'tone' => 'warning',
            ];
        }

        $blockedNoSafeContent = $blocked->filter(fn (array $row): bool => $row['decision']['reason'] === 'no_safe_content_candidate');
        if ($blockedNoSafeContent->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'blocked_no_safe_content',
                'title' => trans_choice('{1} 1 location needs a content idea|[2,*] :count locations need a content idea', $blockedNoSafeContent->count(), ['count' => $blockedNoSafeContent->count()]),
                'count' => $blockedNoSafeContent->count(),
                'detail' => __('Add an idea or refresh suggestions so Greplio can recommend content.'),
                'tone' => 'info',
            ];
        }

        $blockedNoDestination = $blocked->filter(fn (array $row): bool => $row['decision']['reason'] === 'no_verified_destination');
        if ($blockedNoDestination->isNotEmpty()) {
            $needsYou[] = [
                'key' => 'blocked_no_destination',
                'title' => trans_choice('{1} 1 location needs a Google connection|[2,*] :count locations need a Google connection', $blockedNoDestination->count(), ['count' => $blockedNoDestination->count()]),
                'count' => $blockedNoDestination->count(),
                'detail' => __('Connect the Google Business Profile so content can be published.'),
                'tone' => 'info',
            ];
        }

        return [
            'found' => $found,
            'best_next_content' => $bestNextContent,
            'needs_you' => array_slice($needsYou, 0, 5),
            'next' => [
                __('Greplio will keep monitoring posting cadence and recommend the next content idea when a location needs it.'),
            ],
            'metrics' => [
                'locations_total' => $rows->count(),
                'locations_current' => $rows->filter(fn (array $row): bool => $row['decision']['state'] === self::STATE_CURRENT)->count(),
                'locations_needing_content' => $needing->count(),
                'locations_blocked' => $blocked->count(),
                'locations_blocked_no_safe_content' => $blockedNoSafeContent->count(),
            ],
            'decisions' => $rows
                ->map(fn (array $row): array => $this->publicDecision($row['location'], $row['decision']))
                ->values()
                ->all(),
            'empty' => $rows->isEmpty(),
        ];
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
            'reason' => $decision['reason'],
            'cadence_status' => $decision['cadence_status'],
            'days_since_latest' => $decision['days_since_latest'],
            'ready_drafts' => $decision['ready_drafts'],
            'scheduled_posts' => $decision['scheduled_posts'],
            'best_candidate' => $decision['best_candidate'],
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
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function decision(string $state, bool $contentNeeded, string $reason, array $base): array
    {
        return array_merge($base, [
            'state' => $state,
            'content_needed' => $contentNeeded,
            'reason' => $reason,
        ]);
    }
}
