<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\LocationStatus;
use App\Constants\SocialPlatform;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use App\Services\Greplio\GoogleProfileHealthService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 4C — Visibility Action Bridge.
 *
 * Narrow deterministic routing: the Local Visibility Manager owns the
 * observation/decision, the AI explains, and EXISTING domain managers own
 * actual work. This bridge decides ONLY whether an opportunity is already
 * handled, deferred, queued for an existing manager, waiting on a human, or
 * simply monitored. It never calls providers, never calls AI, never
 * auto-publishes, and never bypasses GoogleContentManagerDecisionService
 * (the final authority on whether content is actually needed).
 */
class LocalVisibilityActionBridgeService
{
    public const STATE_MONITOR = 'monitor';

    public const STATE_ALREADY_HANDLED = 'already_handled';

    public const STATE_DEFERRED = 'deferred_until_eligible';

    public const STATE_QUEUED = 'queued_for_existing_manager';

    public const STATE_NEEDS_HUMAN = 'needs_human';

    public const STATE_BLOCKED = 'blocked';

    public const STATE_NO_CLEAR_ACTION = 'no_clear_action';

    public const STATE_FUTURE_OWNER_NOT_AVAILABLE = 'future_owner_not_available';

    public const OWNER_CONTENT_MANAGER = 'content_manager';

    public const OWNER_REVIEW_GROWTH = 'review_growth';

    public const OWNER_PROFILE_HEALTH = 'profile_health';

    public const OWNER_HUMAN = 'human';

    public const OWNER_NONE = 'none';

    public const TYPE_NO_ACTION = 'no_action';

    public const TYPE_CONTENT_SLOT_COVERED = 'content_slot_covered';

    public const TYPE_VISIBILITY_CANDIDATE_QUEUED = 'visibility_candidate_queued';

    public const TYPE_REVIEW_PREPARED_CONTENT = 'review_prepared_content';

    public const TYPE_CONNECT_GOOGLE = 'connect_google';

    public const TYPE_HUMAN_REVIEW = 'human_review';

    public const TYPE_MONITOR = 'monitor';

    /** Suggestion statuses that count as an active, visible candidate. */
    private const ACTIVE_CANDIDATE_STATUSES = ['suggested', 'planned', 'needs_verification'];

    public function __construct(
        private readonly LocalVisibilityManagerDecisionService $decisionService,
        private readonly GoogleContentManagerDecisionService $contentDecision,
        private readonly LocationAccessService $locationAccess,
        private readonly LocalVisibilityManagerAnalysisService $analysis,
    ) {}

    /**
     * Full bounded action-routing contract for one location decision.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function routeFor(Location $location, array $decision, bool $allowWrites = false): array
    {
        $fingerprint = $this->analysis->fingerprint($this->analysis->evidencePacket($location, $decision));

        if ($decision['state'] === LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA
            || $decision['priority_query'] === null) {
            return $this->contract($location, $decision, self::STATE_NO_CLEAR_ACTION, self::OWNER_NONE, self::TYPE_NO_ACTION, $fingerprint);
        }

        if ($allowWrites && $decision['recommendation_type'] !== LocalVisibilityManagerDecisionService::RECOMMENDATION_CONTENT_RELEVANCE_OPPORTUNITY) {
            $this->dismissActiveVisibilityCandidates($location, 'opportunity_resolved_or_changed');
        }

        return match ($decision['recommendation_type']) {
            LocalVisibilityManagerDecisionService::RECOMMENDATION_CONTENT_RELEVANCE_OPPORTUNITY => $this->contentBridge($location, $decision, $fingerprint, $allowWrites),
            LocalVisibilityManagerDecisionService::RECOMMENDATION_REVIEW_GROWTH_OPPORTUNITY => $this->reviewBridge($location, $decision, $fingerprint),
            LocalVisibilityManagerDecisionService::RECOMMENDATION_PROFILE_COMPLETENESS_OPPORTUNITY => $this->profileBridge($location, $decision, $fingerprint),
            LocalVisibilityManagerDecisionService::RECOMMENDATION_CATEGORY_REVIEW_REQUIRED => $this->categoryBridge($location, $decision, $fingerprint),
            default => $this->contract($location, $decision, self::STATE_MONITOR, self::OWNER_NONE, self::TYPE_MONITOR, $fingerprint),
        };
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function routeForLocations(Tenant $tenant, array $locationIds, bool $allowWrites = false): Collection
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->get();

        return $locations
            ->map(fn (Location $location): array => $this->routeFor($location, $this->decisionService->decisionFor($location), $allowWrites))
            ->values();
    }

    /**
     * Attach a compact action state to page decisions (display only).
     *
     * @param  Collection<int, array<string, mixed>>  $decisions
     * @return Collection<int, array<string, mixed>>
     */
    public function attachToDecisions(Collection $decisions): Collection
    {
        return $decisions->map(function (array $decision): array {
            $location = Location::query()->find((int) $decision['location_id']);
            $decision['action'] = $location !== null
                ? $this->routeFor($location, $decision)
                : null;

            /** @var array<string, mixed> */
            return $decision;
        });
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function contentBridge(Location $location, array $decision, string $fingerprint, bool $allowWrites): array
    {
        $content = $this->contentDecision->needsContent($location);
        if ($allowWrites) {
            // Supersede candidates from older fingerprints so stale deferred
            // work never remains current.
            $this->supersedeStaleVisibilityCandidates($location, $fingerprint);
        }
        $preparedPost = $this->managerPreparedPost($location);
        $connectionMissing = ! $this->hasGoogleDestination($location);
        $humanReason = [];

        // Content Manager is the authority: it says the slot is covered when
        // cadence is current, a ready/scheduled/queued post exists, or a
        // recent confirmed publication exists.
        $slotCovered = $content['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_NO
            || ($content['ready_draft_exists'] ?? false) === true
            || ($content['scheduled_post_exists'] ?? false) === true
            || ($content['days_since_latest_confirmed_post'] ?? null) !== null
                && (int) ($content['days_since_latest_confirmed_post'] ?? 0) < GoogleProfileHealthService::CADENCE_DAYS_THRESHOLD;

        if ($preparedPost !== null) {
            // Existing manager-prepared work currently occupies the slot.
            $humanReason[] = 'Review the post Greplio already prepared.';
            if ($connectionMissing) {
                $humanReason[] = 'Reconnect Google before publication.';
            }

            return $this->contract(
                $location,
                $decision,
                self::STATE_ALREADY_HANDLED,
                self::OWNER_CONTENT_MANAGER,
                self::TYPE_REVIEW_PREPARED_CONTENT,
                $fingerprint,
                targetResourceId: (int) $preparedPost->id,
                alreadyHandled: true,
                needsHuman: true,
                humanReason: implode(' ', $humanReason),
                deepLink: 'google_posts',
                actionReason: 'Greplio already has a post prepared, so it will not create another one now. The visibility opportunity is retained for a later eligible content cycle.',
                connectGoogle: $connectionMissing,
            );
        }

        if ($slotCovered) {
            return $this->contract(
                $location,
                $decision,
                self::STATE_DEFERRED,
                self::OWNER_CONTENT_MANAGER,
                self::TYPE_CONTENT_SLOT_COVERED,
                $fingerprint,
                deferred: true,
                actionReason: 'The current content slot is covered by existing work. This visibility opportunity stays available for the next appropriate content cycle.',
                connectGoogle: $connectionMissing && $this->contentQueued($location),
            );
        }

        $existingCandidate = $this->activeVisibilityCandidate($location, $fingerprint);
        if ($existingCandidate !== null) {
            return $this->contract(
                $location,
                $decision,
                self::STATE_ALREADY_HANDLED,
                self::OWNER_CONTENT_MANAGER,
                self::TYPE_VISIBILITY_CANDIDATE_QUEUED,
                $fingerprint,
                targetResourceId: (int) $existingCandidate->id,
                alreadyHandled: true,
                deepLink: 'suggestions',
                actionReason: 'A grounded visibility content candidate already exists for Content Manager to consider when it opens the next slot.',
            );
        }

        if ($this->recentlyDismissedVisibilityCandidate($location, $fingerprint) !== null) {
            return $this->contract(
                $location,
                $decision,
                self::STATE_DEFERRED,
                self::OWNER_CONTENT_MANAGER,
                self::TYPE_CONTENT_SLOT_COVERED,
                $fingerprint,
                deferred: true,
                actionReason: 'A visibility candidate for this decision was recently dismissed; it is not recreated immediately.',
            );
        }

        if ($allowWrites
            && $content['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES
            && $content['can_prepare_post'] === true) {
            $candidate = $this->createVisibilityCandidate($location, $decision, $fingerprint);

            return $this->contract(
                $location,
                $decision,
                $candidate !== null ? self::STATE_QUEUED : self::STATE_DEFERRED,
                self::OWNER_CONTENT_MANAGER,
                $candidate !== null ? self::TYPE_VISIBILITY_CANDIDATE_QUEUED : self::TYPE_CONTENT_SLOT_COVERED,
                $fingerprint,
                targetResourceId: $candidate?->id,
                canPrepareNow: true,
                deepLink: 'suggestions',
                actionReason: $candidate !== null
                    ? 'One grounded visibility content candidate was created for the existing Content Manager queue; Content Manager decides whether and when to use it.'
                    : 'Deferred safely: no equivalent candidate could be created.',
            );
        }

        return $this->contract(
            $location,
            $decision,
            self::STATE_DEFERRED,
            self::OWNER_CONTENT_MANAGER,
            self::TYPE_CONTENT_SLOT_COVERED,
            $fingerprint,
            deferred: true,
            actionReason: $allowWrites
                ? 'Content Manager does not currently allow a safe candidate, so this visibility opportunity is deferred.'
                : 'A grounded visibility candidate can be queued for Content Manager when the background chain runs; nothing is written on page view.',
        );
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function reviewBridge(Location $location, array $decision, string $fingerprint): array
    {
        // No deterministic Review Growth preparation owner exists in this
        // product yet; never invent one and never send review requests.
        return $this->contract(
            $location,
            $decision,
            self::STATE_FUTURE_OWNER_NOT_AVAILABLE,
            self::OWNER_REVIEW_GROWTH,
            self::TYPE_NO_ACTION,
            $fingerprint,
            actionReason: 'Greplio does not yet have a safe Review Growth preparation owner. It will keep monitoring and never sends review requests automatically.',
        );
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function profileBridge(Location $location, array $decision, string $fingerprint): array
    {
        return $this->contract(
            $location,
            $decision,
            self::STATE_NEEDS_HUMAN,
            self::OWNER_PROFILE_HEALTH,
            self::TYPE_HUMAN_REVIEW,
            $fingerprint,
            needsHuman: true,
            humanReason: 'Review your Google profile fields in Profile Health. Greplio never changes Google profile data automatically.',
            deepLink: 'profile_health',
            actionReason: 'Profile completion is a human-reviewed opportunity; no Google write is performed.',
        );
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function categoryBridge(Location $location, array $decision, string $fingerprint): array
    {
        return $this->contract(
            $location,
            $decision,
            self::STATE_NEEDS_HUMAN,
            self::OWNER_HUMAN,
            self::TYPE_HUMAN_REVIEW,
            $fingerprint,
            needsHuman: true,
            humanReason: 'Google category data needs human review before any visibility work continues.',
            deepLink: 'locations',
            actionReason: 'Category review is always human-reviewed; no automatic Google category modification.',
        );
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function contract(
        Location $location,
        array $decision,
        string $state,
        string $owner,
        string $actionType,
        string $fingerprint,
        ?int $targetResourceId = null,
        bool $canPrepareNow = false,
        bool $alreadyHandled = false,
        bool $deferred = false,
        bool $needsHuman = false,
        ?string $humanReason = null,
        ?string $deepLink = null,
        ?string $actionReason = null,
        bool $connectGoogle = false,
    ): array {
        return [
            'action_state' => $state,
            'recommendation_type' => $decision['recommendation_type'],
            'action_owner' => $owner,
            'action_type' => $actionType,
            'action_reason' => $actionReason,
            'visibility_fingerprint' => $fingerprint,
            'target_location_id' => (int) $location->id,
            'target_resource_id' => $targetResourceId,
            'can_prepare_now' => $canPrepareNow,
            'already_handled' => $alreadyHandled,
            'deferred' => $deferred,
            'needs_human' => $needsHuman,
            'human_reason' => $humanReason,
            'connect_google' => $connectGoogle,
            'next_check' => $this->nextCheck($state),
            'deep_link' => $deepLink,
            'provenance' => [
                'source' => 'local_visibility_action_bridge',
                'priority_query' => $decision['priority_query'],
                'priority_reason_code' => $decision['priority_reason_code'],
                'near_position' => $decision['near_position'],
                'market_position' => $decision['market_position'],
                'market_trend' => $decision['market_trend'],
                'recommendation_type' => $decision['recommendation_type'],
            ],
        ];
    }

    private function nextCheck(string $state): ?string
    {
        if (in_array($state, [self::STATE_DEFERRED, self::STATE_MONITOR, self::STATE_NO_CLEAR_ACTION, self::STATE_FUTURE_OWNER_NOT_AVAILABLE], true)) {
            return now()->addDays(max(1, (int) config('services.greplio.local_visibility.refresh_cadence_days', 7)))->toDateString();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function createVisibilityCandidate(Location $location, array $decision, string $fingerprint): ?LocationSeoSuggestion
    {
        // One active visibility candidate per (location, fingerprint).
        if ($this->activeVisibilityCandidate($location, $fingerprint) !== null) {
            return null;
        }

        $this->supersedeStaleVisibilityCandidates($location, $fingerprint);
        $profile = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();
        $category = (string) ($profile?->primary_category ?: 'local');
        $city = (string) ($location->city ?: 'your area');
        $title = __(':category evenings in :city', ['category' => $category, 'city' => $city]);

        try {
            $candidate = LocationSeoSuggestion::create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'priority' => 'medium',
                'status' => 'suggested',
                'title' => $title,
                'summary' => __('Broader :category discovery for customers searching near :city.', ['category' => $category, 'city' => $city]),
                'suggested_post_title' => $title,
                'language_code' => (string) config('services.greplio.local_visibility.language_name', 'English'),
                'generated_at' => now(),
                'post_source' => 'local_visibility',
                'reason' => 'Grounded local-visibility content opportunity for the next eligible content cycle.',
                'evidence' => [
                    [
                        'source' => 'local_visibility',
                        'detail' => 'Priority query observed at near #'.($decision['near_position'] ?? '—').' vs market #'.($decision['market_position'] ?? '—').'.',
                    ],
                ],
                'metadata' => [
                    'source' => 'local_visibility',
                    'created_by' => 'local_visibility_action_bridge',
                    'visibility' => [
                        'priority_query' => $decision['priority_query'],
                        'priority_reason_code' => $decision['priority_reason_code'],
                        'near_position' => $decision['near_position'],
                        'market_position' => $decision['market_position'],
                        'market_trend' => $decision['market_trend'],
                        'visibility_fingerprint' => $fingerprint,
                        'observed_at' => $decision['observed_at'],
                        'recommendation_type' => $decision['recommendation_type'],
                    ],
                ],
            ]);

            Log::info('greplio.local_visibility.bridge_candidate_created', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'candidate_id' => (int) $candidate->id,
                'visibility_fingerprint' => $fingerprint,
                'priority_query' => $decision['priority_query'],
            ]);

            return $candidate;
        } catch (Throwable $exception) {
            Log::warning('greplio.local_visibility.bridge_candidate_create_failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'visibility_fingerprint' => $fingerprint,
            ]);

            return null;
        }
    }

    private function activeVisibilityCandidate(Location $location, string $fingerprint): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->whereIn('status', self::ACTIVE_CANDIDATE_STATUSES)
            ->where('metadata->source', 'local_visibility')
            ->where('metadata->visibility->visibility_fingerprint', $fingerprint)
            ->latest('id')
            ->first();
    }

    private function supersedeStaleVisibilityCandidates(Location $location, string $currentFingerprint): void
    {
        LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->whereIn('status', self::ACTIVE_CANDIDATE_STATUSES)
            ->where('metadata->source', 'local_visibility')
            ->where('metadata->visibility->visibility_fingerprint', '!=', $currentFingerprint)
            ->each(function (LocationSeoSuggestion $suggestion) use ($currentFingerprint): void {
                $metadata = is_array($suggestion->metadata) ? $suggestion->metadata : [];
                $visibility = is_array($metadata['visibility'] ?? null) ? $metadata['visibility'] : [];
                $visibility['superseded_by_fingerprint'] = $currentFingerprint;
                $metadata['visibility'] = $visibility;
                $suggestion->forceFill(['status' => 'dismissed', 'metadata' => $metadata])->save();
            });
    }

    private function recentlyDismissedVisibilityCandidate(Location $location, string $fingerprint): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->where('status', 'dismissed')
            ->where('metadata->source', 'local_visibility')
            ->where('metadata->visibility->visibility_fingerprint', $fingerprint)
            ->where('updated_at', '>=', now()->subDays(30))
            ->latest('id')
            ->first();
    }

    private function dismissActiveVisibilityCandidates(Location $location, string $reason): void
    {
        LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->whereIn('status', self::ACTIVE_CANDIDATE_STATUSES)
            ->where('metadata->source', 'local_visibility')
            ->each(function (LocationSeoSuggestion $suggestion) use ($reason): void {
                $metadata = is_array($suggestion->metadata) ? $suggestion->metadata : [];
                $visibility = is_array($metadata['visibility'] ?? null) ? $metadata['visibility'] : [];
                $visibility['dismissed_reason'] = $reason;
                $metadata['visibility'] = $visibility;
                $suggestion->forceFill(['status' => 'dismissed', 'metadata' => $metadata])->save();
            });
    }

    private function managerPreparedPost(Location $location): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', ['draft', 'ready'])
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->latest('id')
            ->first();
    }

    private function contentQueued(Location $location): bool
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', ['ready', 'scheduled', 'submitted', 'publishing', 'waiting_for_google'])
            ->exists();
    }

    private function hasGoogleDestination(Location $location): bool
    {
        try {
            app(LocationSocialDestinationResolver::class)
                ->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
