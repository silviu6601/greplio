<?php

namespace App\Services\Greplio;

use App\Constants\CustomerDataSourceHealth;
use App\Constants\CustomerVisitEventStatus;
use App\Constants\GreplioActionType;
use App\Constants\GreplioCapability;
use App\Constants\GreplioExecutionDecision;
use App\Constants\GreplioReadinessState;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\SocialPlatform;
use App\Dto\GreplioNextBestActionCandidate;
use App\Models\BusinessIssue;
use App\Models\CustomerVisitEvent;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\DataHub\CustomerDataSourceHealthService;
use App\Services\Greplio\GoLive\GreplioGoLiveReadinessService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 5A — Greplio Next Best Action foundation.
 *
 * Deterministic arbitration layer. It NEVER re-diagnoses reviews, content
 * need, profile health, or visibility; it consumes canonical outputs from
 * the existing specialized managers, removes duplicates/stale/resolved work,
 * ranks by explicit named priority classes, applies deterministic
 * tie-breaking, and returns ONE primary action (optionally with audit
 * runner-up). No AI, no providers, no writes.
 */
class GreplioNextBestActionService
{
    public const PRIORITY_PROTECT_CUSTOMER_REPUTATION = 'protect_customer_reputation';

    public const PRIORITY_UNBLOCK_PREPARED_VALUE = 'unblock_prepared_value';

    public const PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED = 'respond_to_active_customer_need';

    public const PRIORITY_REVIEW_PREPARED_WORK = 'review_prepared_work';

    public const PRIORITY_FIX_FOUNDATIONAL_PROFILE_GAP = 'fix_foundational_profile_gap';

    public const PRIORITY_PURSUE_GROWTH_OPPORTUNITY = 'pursue_growth_opportunity';

    public const PRIORITY_MONITOR = 'monitor';

    /**
     * Explicit priority bands (documented product heuristics, not an opaque
     * score). Lower number = higher priority.
     *
     * @var array<string, int>
     */
    private const PRIORITY_ORDER = [
        self::PRIORITY_PROTECT_CUSTOMER_REPUTATION => 1,
        self::PRIORITY_UNBLOCK_PREPARED_VALUE => 2,
        self::PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED => 3,
        self::PRIORITY_REVIEW_PREPARED_WORK => 4,
        self::PRIORITY_FIX_FOUNDATIONAL_PROFILE_GAP => 5,
        self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY => 6,
        self::PRIORITY_MONITOR => 7,
    ];

    /** Profile issues that materially affect the Google profile. */
    private const SIGNIFICANT_PROFILE_CODES = [
        'missing-website',
        'missing-phone',
        'missing-hours',
        'missing-address',
        'profile_completeness',
    ];

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly ManagerSignalResolver $signals,
        private readonly GoogleContentManagerDecisionService $contentDecision,
        private readonly GoogleProfileHealthService $profileHealth,
        private readonly LocalVisibilityManagerDecisionService $visibilityDecision,
        private readonly LocalVisibilityActionBridgeService $visibilityBridge,
        private readonly BusinessIssueManagerService $issueManager,
        private readonly ReviewGrowthManagerDecisionService $reviewGrowth,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function determineFor(Tenant $tenant, User $user): array
    {
        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        $candidates = collect([
            ...$this->reviewCandidates($tenant, $locationIds),
            ...$this->contentCandidates($tenant, $locationIds),
            ...$this->profileCandidates($tenant, $user, $locationIds),
            ...$this->visibilityCandidates($tenant, $locationIds),
            ...$this->issueCandidates($tenant, $locationIds),
            ...$this->reviewGrowthCandidates($tenant, $locationIds),
            ...$this->customerDataCandidates($tenant, $locationIds),
            ...$this->operationsCandidates($tenant, $locationIds),
            ...$this->setupCandidates($tenant, $locationIds),
        ])->filter(fn (GreplioNextBestActionCandidate $candidate): bool => $this->candidateAllowedByPlan($tenant, $candidate));

        $candidates = $candidates->values();

        [$candidates, $autonomyHandled] = $this->applyAutonomyAwareness($tenant, $locationIds, $candidates);

        $beforeDedupe = $candidates->count();
        $unique = $this->dedupe($candidates);
        $ranked = $unique
            ->sortBy(fn (GreplioNextBestActionCandidate $candidate): string => $candidate->stableKey)
            ->sortBy(fn (GreplioNextBestActionCandidate $candidate): string => (string) ($candidate->observedAt ?? '9999-12-31T00:00:00+00:00'))
            ->sortBy(fn (GreplioNextBestActionCandidate $candidate): int => $this->sortKey($candidate))
            ->values();

        /** @var GreplioNextBestActionCandidate|null $winner */
        $winner = $ranked->first();
        /** @var GreplioNextBestActionCandidate|null $runnerUp */
        $runnerUp = $ranked->get(1);

        return [
            'winner' => $winner?->toArray(),
            'runner_up' => $runnerUp?->toArray(),
            'total_candidates' => $unique->count(),
            'candidates_considered' => $unique->map->toArray()->values()->all(),
            'greplio_handling_count' => $autonomyHandled,
            'duplicates_suppressed' => max(0, $beforeDedupe - $unique->count()),
            'monitoring_count' => $ranked
                ->filter(fn (GreplioNextBestActionCandidate $candidate): bool => $candidate->needsHuman === false)
                ->count(),
            'why_winner_beat_runner_up' => $this->whyWinner($winner, $runnerUp),
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function candidateAllowedByPlan(Tenant $tenant, GreplioNextBestActionCandidate $candidate): bool
    {
        $capability = $this->managerCapability((string) $candidate->sourceManager);
        if ($capability === null) {
            return true;
        }

        return app(GreplioEntitlementService::class)->canUse($tenant, $capability);
    }

    private function managerCapability(string $sourceManager): ?string
    {
        return match ($sourceManager) {
            'review_manager', 'business_issue' => GreplioCapability::CORE_REVIEWS,
            'profile_health' => GreplioCapability::PROFILE_HEALTH,
            'content_manager' => GreplioCapability::GOOGLE_POSTS,
            'review_growth' => GreplioCapability::REVIEW_GROWTH,
            'customer_data' => GreplioCapability::CUSTOMER_DATA_INGESTION,
            'operations' => GreplioCapability::OPERATIONS_MANAGER,
            'local_visibility' => GreplioCapability::LOCAL_VISIBILITY,
            'autonomy' => GreplioCapability::AUTONOMY,
            default => null,
        };
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function reviewCandidates(Tenant $tenant, array $locationIds): array
    {
        $candidates = [];
        $decisionIds = $this->signals->needsHumanDecisionReviewIds($tenant, $locationIds);

        if ($decisionIds->isNotEmpty()) {
            $location = $this->locationOfMost($tenant, $locationIds, $decisionIds->all());
            $oldest = Review::query()
                ->whereIn('id', $decisionIds->all())
                ->orderBy('reviewed_at')
                ->first();

            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'review_manager',
                actionOwner: 'review_manager',
                actionType: 'review_human_decision',
                reasonCode: 'risky_or_reportable_review_needs_decision',
                title: 'A review needs your decision',
                summary: $location !== null
                    ? __('A sensitive or reportable review for :location needs your decision.', ['location' => $location->name])
                    : __('A sensitive or reportable review needs your decision.'),
                priorityClass: self::PRIORITY_PROTECT_CUSTOMER_REPUTATION,
                businessImpactType: 'customer_reputation',
                urgency: 100,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: false,
                blocksExistingValue: false,
                targetLocationId: $location?->id,
                targetLocationName: $location?->name,
                targetResourceType: 'review',
                targetResourceId: $oldest?->id,
                deepLink: 'reviews',
                freshness: 'current',
                observedAt: $this->dateTimeOrNull($oldest?->reviewed_at),
                stableKey: 'review:human_decision',
                sourceEvidenceFingerprint: null,
                whyNow: __('Protecting the customer relationship outranks growth work.'),
            );
        }

        $unanswered = $this->signals->unansweredReviewIds($tenant, $locationIds)
            ->diff($decisionIds)
            ->diff($this->reviewsWithPendingDrafts($tenant, $locationIds))
            ->values();

        if ($unanswered->isNotEmpty()) {
            $location = $this->locationOfMost($tenant, $locationIds, $unanswered->all());
            $oldest = Review::query()
                ->whereIn('id', $unanswered->all())
                ->orderBy('reviewed_at')
                ->first();

            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'review_manager',
                actionOwner: 'review_manager',
                actionType: 'answer_review',
                reasonCode: 'unanswered_review_needs_reply',
                title: 'Answer more reviews',
                summary: $location !== null
                    ? __(':location has reviews that still need replies.', ['location' => $location->name])
                    : __('Some reviews still need replies.'),
                priorityClass: self::PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED,
                businessImpactType: 'customer_service',
                urgency: 50,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: false,
                blocksExistingValue: false,
                targetLocationId: $location?->id,
                targetLocationName: $location?->name,
                targetResourceType: 'review',
                targetResourceId: $oldest?->id,
                deepLink: 'reviews',
                freshness: 'current',
                observedAt: $this->dateTimeOrNull($oldest?->reviewed_at),
                stableKey: 'review:reply',
                sourceEvidenceFingerprint: null,
                whyNow: __('An active customer need is more urgent than growth work.'),
            );
        }

        $pendingDrafts = $this->pendingReplyDrafts($tenant, $locationIds);
        if ($pendingDrafts->isNotEmpty()) {
            $draft = $pendingDrafts->first();
            $location = Location::query()->find((int) ($draft->location_id ?? 0));

            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'review_manager',
                actionOwner: 'review_manager',
                actionType: 'review_reply_approval',
                reasonCode: 'prepared_reply_awaiting_approval',
                title: 'Review prepared reply drafts',
                summary: $location !== null
                    ? __('Greplio prepared reply drafts for :location that are waiting for your approval.', ['location' => $location->name])
                    : __('Greplio prepared reply drafts waiting for your approval.'),
                priorityClass: self::PRIORITY_REVIEW_PREPARED_WORK,
                businessImpactType: 'customer_service',
                urgency: 40,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: true,
                blocksExistingValue: false,
                targetLocationId: $location?->id,
                targetLocationName: $location?->name,
                targetResourceType: 'reply_draft',
                targetResourceId: (int) $draft->id,
                deepLink: 'reviews',
                freshness: 'current',
                observedAt: $draft->created_at?->toDateTimeString(),
                stableKey: 'review:reply_approval',
                sourceEvidenceFingerprint: null,
                whyNow: __('Prepared work is waiting on your review.'),
            );
        }

        return $candidates;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function contentCandidates(Tenant $tenant, array $locationIds): array
    {
        $candidates = [];
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->get();

        foreach ($locations as $location) {
            $prepared = $this->managerPreparedPost($location);
            if ($prepared !== null) {
                $connectionVerified = $this->hasGoogleDestination($location);

                if (! $connectionVerified) {
                    $candidates[] = new GreplioNextBestActionCandidate(
                        sourceManager: 'content_manager',
                        actionOwner: 'content_manager',
                        actionType: 'connect_google_for_prepared_post',
                        reasonCode: 'prepared_post_blocked_by_google_connection',
                        title: 'Connect Google before publication',
                        summary: __(':name has a prepared Google post waiting on Google connection.', ['name' => $location->name]),
                        priorityClass: self::PRIORITY_UNBLOCK_PREPARED_VALUE,
                        businessImpactType: 'unblock_prepared_value',
                        urgency: 90,
                        needsHuman: true,
                        greplioAlreadyHandling: false,
                        preparedWorkExists: true,
                        blocksExistingValue: true,
                        targetLocationId: (int) $location->id,
                        targetLocationName: (string) $location->name,
                        targetResourceType: 'google_post',
                        targetResourceId: (int) $prepared->id,
                        deepLink: 'locations',
                        freshness: 'current',
                        observedAt: $prepared->created_at?->toDateTimeString(),
                        stableKey: 'content:connect_google:'.$location->id,
                        sourceEvidenceFingerprint: null,
                        whyNow: __('Greplio already prepared the post; Google connection is blocking it from being published.'),
                    );
                } else {
                    $candidates[] = new GreplioNextBestActionCandidate(
                        sourceManager: 'content_manager',
                        actionOwner: 'content_manager',
                        actionType: 'review_prepared_post',
                        reasonCode: 'prepared_post_awaiting_review',
                        title: 'Review the prepared Google post',
                        summary: __('Greplio prepared a Google post for :name; it is waiting for your review.', ['name' => $location->name]),
                        priorityClass: self::PRIORITY_REVIEW_PREPARED_WORK,
                        businessImpactType: 'complete_prepared_work',
                        urgency: 60,
                        needsHuman: true,
                        greplioAlreadyHandling: false,
                        preparedWorkExists: true,
                        blocksExistingValue: false,
                        targetLocationId: (int) $location->id,
                        targetLocationName: (string) $location->name,
                        targetResourceType: 'google_post',
                        targetResourceId: (int) $prepared->id,
                        deepLink: 'google_posts',
                        freshness: 'current',
                        observedAt: $prepared->created_at?->toDateTimeString(),
                        stableKey: 'content:prepared_post:'.$location->id,
                        sourceEvidenceFingerprint: null,
                        whyNow: __('Greplio already prepared the post; it is waiting for your review.'),
                    );
                }

                continue;
            }

            $content = $this->contentDecision->needsContent($location);
            if ($content['content_needed'] !== GoogleContentManagerDecisionService::CONTENT_NEEDED_YES) {
                continue;
            }

            $connectionVerified = $this->hasGoogleDestination($location);

            if ($content['can_prepare_post'] === true && ! $connectionVerified) {
                $candidates[] = new GreplioNextBestActionCandidate(
                    sourceManager: 'content_manager',
                    actionOwner: 'content_manager',
                    actionType: 'connect_google_for_content',
                    reasonCode: 'content_gap_blocked_by_google_connection',
                    title: 'Publish a fresh Google update',
                    summary: __(':name needs fresh Google content. A content idea is available — connect Google before publishing.', ['name' => $location->name]),
                    priorityClass: self::PRIORITY_UNBLOCK_PREPARED_VALUE,
                    businessImpactType: 'unblock_prepared_value',
                    urgency: 80,
                    needsHuman: true,
                    greplioAlreadyHandling: false,
                    preparedWorkExists: false,
                    blocksExistingValue: true,
                    targetLocationId: (int) $location->id,
                    targetLocationName: (string) $location->name,
                    targetResourceType: 'google_connection',
                    targetResourceId: null,
                    deepLink: 'suggestions',
                    freshness: 'current',
                    observedAt: null,
                    stableKey: 'content:connect_google:'.$location->id,
                    sourceEvidenceFingerprint: null,
                    whyNow: __('A content idea is available but Google must be connected before it can be published.'),
                );
            } elseif ($content['can_prepare_post'] === true) {
                $candidates[] = new GreplioNextBestActionCandidate(
                    sourceManager: 'content_manager',
                    actionOwner: 'content_manager',
                    actionType: 'content_opportunity',
                    reasonCode: 'grounded_content_candidate_available',
                    title: 'Fresh Google content opportunity',
                    summary: __(':name could use fresh Google content; Greplio has a grounded candidate.', ['name' => $location->name]),
                    priorityClass: self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY,
                    businessImpactType: 'growth',
                    urgency: 30,
                    needsHuman: false,
                    greplioAlreadyHandling: true,
                    preparedWorkExists: false,
                    blocksExistingValue: false,
                    targetLocationId: (int) $location->id,
                    targetLocationName: (string) $location->name,
                    targetResourceType: 'content_candidate',
                    targetResourceId: null,
                    deepLink: 'suggestions',
                    freshness: 'current',
                    observedAt: null,
                    stableKey: 'content:opportunity:'.$location->id,
                    sourceEvidenceFingerprint: null,
                    whyNow: __('Content Manager is working on this; no human action is required yet.'),
                );
            }
        }

        return $candidates;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function profileCandidates(Tenant $tenant, User $user, array $locationIds): array
    {
        $issues = $this->profileHealth->issuesForTenant($tenant->id, $user, $tenant)
            ->filter(fn (array $issue): bool => in_array($issue['code'] ?? null, self::SIGNIFICANT_PROFILE_CODES, true))
            ->values();

        if ($issues->isEmpty()) {
            return [];
        }

        $locationId = $this->mostAffectedLocationId($issues->groupBy('location_id')->map->count());
        $location = Location::query()->find($locationId);

        return [new GreplioNextBestActionCandidate(
            sourceManager: 'profile_health',
            actionOwner: 'profile_health',
            actionType: 'profile_foundational_gap',
            reasonCode: 'foundational_profile_fields_missing',
            title: 'Google profile needs attention',
            summary: $location !== null
                ? __(':location is missing foundational Google profile information.', ['location' => $location->name])
                : __('A location is missing foundational Google profile information.'),
            priorityClass: self::PRIORITY_FIX_FOUNDATIONAL_PROFILE_GAP,
            businessImpactType: 'foundational_profile',
            urgency: 45,
            needsHuman: true,
            greplioAlreadyHandling: false,
            preparedWorkExists: false,
            blocksExistingValue: false,
            targetLocationId: $location?->id,
            targetLocationName: $location?->name,
            targetResourceType: 'profile',
            targetResourceId: null,
            deepLink: 'profile_health',
            freshness: 'current',
            observedAt: null,
            stableKey: 'profile:foundational',
            sourceEvidenceFingerprint: null,
            whyNow: __('Foundational profile gaps are a human review item; Greplio never changes Google profile data itself.'),
        )];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function visibilityCandidates(Tenant $tenant, array $locationIds): array
    {
        $candidates = [];
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->get();

        foreach ($locations as $location) {
            $decision = $this->visibilityDecision->decisionFor($location);

            if ($decision['state'] === LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA
                || $decision['priority_query'] === null) {
                continue;
            }

            $bridge = $this->visibilityBridge->routeFor($location, $decision, allowWrites: false);

            // already_handled means the underlying content/other manager owns
            // the action — never surface a duplicate visibility action.
            if ($bridge['action_state'] === LocalVisibilityActionBridgeService::STATE_ALREADY_HANDLED) {
                continue;
            }

            // A healthy strong-both decision is monitoring only — no action.
            if ($decision['priority_reason_code'] === LocalVisibilityManagerDecisionService::REASON_STRONG_BOTH) {
                continue;
            }

            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'local_visibility',
                actionOwner: 'local_visibility',
                actionType: 'visibility_opportunity',
                reasonCode: (string) $decision['priority_reason_code'],
                title: 'Broader local visibility opportunity',
                summary: (string) ($bridge['action_reason'] ?? $decision['priority_reason']),
                priorityClass: self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY,
                businessImpactType: 'growth',
                urgency: 20,
                needsHuman: false,
                greplioAlreadyHandling: true,
                preparedWorkExists: false,
                blocksExistingValue: false,
                targetLocationId: (int) $location->id,
                targetLocationName: (string) $location->name,
                targetResourceType: 'visibility',
                targetResourceId: null,
                deepLink: 'local_visibility',
                freshness: (string) $decision['observation_freshness'],
                observedAt: $decision['observed_at'],
                stableKey: 'visibility:'.$location->id,
                sourceEvidenceFingerprint: $bridge['visibility_fingerprint'],
                whyNow: __('A local visibility opportunity is retained; it does not outrank human or reputation actions.'),
            );
        }

        return $candidates;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function issueCandidates(Tenant $tenant, array $locationIds): array
    {
        $candidates = [];
        $issues = $this->issueManager->issuesFor($tenant, $locationIds)
            ->filter(fn (BusinessIssue $issue): bool => in_array($issue->status, [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
                BusinessIssue::STATUS_IMPROVING,
            ], true))
            ->values();

        foreach ($issues as $issue) {
            /** @var Location|null $location */
            $location = $issue->location;
            $severe = $issue->severity === 'high';
            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'business_issue',
                actionOwner: 'business_issue',
                actionType: 'recurring_issue',
                reasonCode: $severe ? 'recurring_high_severity_issue' : 'recurring_issue',
                title: __('Investigate :theme complaints', ['theme' => str_replace('_', ' ', (string) $issue->issue_type)]),
                summary: (string) $issue->summary,
                priorityClass: $severe
                    ? self::PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED
                    : self::PRIORITY_REVIEW_PREPARED_WORK,
                businessImpactType: 'customer_experience',
                urgency: $severe ? 85 : 35,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: $issue->action_resource_id !== null,
                blocksExistingValue: false,
                targetLocationId: (int) $issue->location_id,
                targetLocationName: $location?->name,
                targetResourceType: 'business_issue',
                targetResourceId: (int) $issue->id,
                deepLink: 'growth_and_issues',
                freshness: 'current',
                observedAt: $this->dateTimeOrNull($issue->last_observed_at),
                stableKey: 'issue:'.$issue->id,
                sourceEvidenceFingerprint: $issue->source_fingerprint,
                whyNow: $severe
                    ? __('A recurring customer experience issue needs attention before growth work.')
                    : __('A prepared operational action is waiting to be completed.'),
            );
        }

        return $candidates;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function reviewGrowthCandidates(Tenant $tenant, array $locationIds): array
    {
        $campaign = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->whereIn('status', ['draft', 'ready'])
            ->whereNull('approved_at')
            ->latest('id')
            ->first();

        if ($campaign !== null) {
            $location = $campaign->location;

            return [new GreplioNextBestActionCandidate(
                sourceManager: 'review_growth',
                actionOwner: 'review_growth',
                actionType: 'review_growth_approval',
                reasonCode: 'prepared_campaign_awaiting_approval',
                title: 'Review growth opportunity',
                summary: __(':location has a neutral review request campaign awaiting your approval.', ['location' => $location?->name ?? __('this location')]),
                priorityClass: self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY,
                businessImpactType: 'growth',
                urgency: 25,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: true,
                blocksExistingValue: false,
                targetLocationId: (int) $campaign->location_id,
                targetLocationName: $location?->name,
                targetResourceType: 'review_request_campaign',
                targetResourceId: (int) $campaign->id,
                deepLink: 'growth_and_issues',
                freshness: 'current',
                observedAt: null,
                stableKey: 'review_growth:'.$campaign->location_id,
                sourceEvidenceFingerprint: null,
                whyNow: __('Approve the prepared campaign to start review growth; this never outranks customer-risk or reputation work.'),
            )];
        }

        $priority = $this->reviewGrowth->priorityDecision($tenant, $locationIds);

        if ($priority === null || ! in_array($priority['action_type'], [
            ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN,
            ReviewGrowthManagerDecisionService::ACTION_USE_QR,
        ], true)) {
            return [];
        }

        return [new GreplioNextBestActionCandidate(
            sourceManager: 'review_growth',
            actionOwner: 'review_growth',
            actionType: 'review_growth_approval',
            reasonCode: (string) $priority['state'],
            title: 'Review growth opportunity',
            summary: __(':location has low recent review activity; Greplio prepared a neutral review request campaign awaiting your approval.', ['location' => $priority['location_name']]),
            priorityClass: self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY,
            businessImpactType: 'growth',
            urgency: 25,
            needsHuman: true,
            greplioAlreadyHandling: false,
            preparedWorkExists: true,
            blocksExistingValue: false,
            targetLocationId: (int) $priority['location_id'],
            targetLocationName: (string) $priority['location_name'],
            targetResourceType: 'review_request_campaign',
            targetResourceId: null,
            deepLink: 'growth_and_issues',
            freshness: 'current',
            observedAt: null,
            stableKey: 'review_growth:'.$priority['location_id'],
            sourceEvidenceFingerprint: null,
            whyNow: __('Review growth never outranks customer-risk or reputation work.'),
        )];
    }

    /**
     * Step 9A — customer/visit data source candidates.
     *
     * CONNECT_CUSTOMER_SOURCE: growth opportunity exists but no source is
     * connected for the priority location. MAP_EXTERNAL_LOCATION: recent
     * ingestion events could not be resolved to a Greplio location. Both sit
     * in the growth band and never outrank reputation/customer-risk work.
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function customerDataCandidates(Tenant $tenant, array $locationIds): array
    {
        $candidates = [];

        $priority = $this->reviewGrowth->priorityDecision($tenant, $locationIds);
        if ($priority !== null && in_array($priority['action_type'], [
            ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN,
            ReviewGrowthManagerDecisionService::ACTION_USE_QR,
        ], true)) {
            $location = Location::query()->find((int) $priority['location_id']);
            $health = $location === null
                ? ['state' => CustomerDataSourceHealth::NOT_CONFIGURED]
                : app(CustomerDataSourceHealthService::class)->healthForLocation($location);

            if ($health['state'] === CustomerDataSourceHealth::NOT_CONFIGURED) {
                $candidates[] = new GreplioNextBestActionCandidate(
                    sourceManager: 'customer_data',
                    actionOwner: 'customer_data',
                    actionType: 'connect_customer_source',
                    reasonCode: 'no_customer_source_connected',
                    title: 'Connect a customer/visit source',
                    summary: __(':location has a review-growth opportunity but no customer data source connected yet.', ['location' => (string) ($priority['location_name'] ?? __('this location'))]),
                    priorityClass: self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY,
                    businessImpactType: 'growth',
                    urgency: 20,
                    needsHuman: true,
                    greplioAlreadyHandling: false,
                    preparedWorkExists: false,
                    blocksExistingValue: false,
                    targetLocationId: (int) $priority['location_id'],
                    targetLocationName: (string) ($priority['location_name'] ?? null),
                    targetResourceType: 'customer_data_connection',
                    targetResourceId: null,
                    deepLink: 'customer_data_connections',
                    freshness: 'current',
                    observedAt: null,
                    stableKey: 'customer_source:connect:'.$priority['location_id'],
                    sourceEvidenceFingerprint: null,
                    whyNow: __('Connecting a legitimate customer source unlocks review growth; it never outranks customer-risk or reputation work.'),
                );
            }
        }

        $unresolvedCount = CustomerVisitEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', CustomerVisitEventStatus::UNRESOLVED_LOCATION)
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        if ($unresolvedCount > 0) {
            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'customer_data',
                actionOwner: 'customer_data',
                actionType: 'map_external_location',
                reasonCode: 'unresolved_location_events',
                title: 'Map an external location',
                summary: __(':count customer event(s) could not be matched to a Greplio location. Add an external location mapping.', ['count' => $unresolvedCount]),
                priorityClass: self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY,
                businessImpactType: 'growth',
                urgency: 20,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: false,
                blocksExistingValue: false,
                targetLocationId: null,
                targetLocationName: null,
                targetResourceType: 'customer_data_connection',
                targetResourceId: null,
                deepLink: 'customer_data_connections',
                freshness: 'current',
                observedAt: null,
                stableKey: 'customer_source:map',
                sourceEvidenceFingerprint: null,
                whyNow: __('Resolving location mappings keeps the customer source usable; it never outranks customer-risk or reputation work.'),
            );
        }

        return $candidates;
    }

    /**
     * Step 10A — autonomy awareness.
     *
     * If a standing policy already authorizes automatic execution for a
     * candidate's action, Greplio is handling it and it must NOT appear as a
     * human task. Failed autonomous actions become human exceptions instead.
     *
     * @param  Collection<int, GreplioNextBestActionCandidate>  $candidates
     * @return array{0: Collection<int, GreplioNextBestActionCandidate>, 1: int}
     */
    private function applyAutonomyAwareness(Tenant $tenant, array $locationIds, Collection $candidates): array
    {
        $handled = 0;
        $remaining = collect();

        foreach ($candidates as $candidate) {
            if ($candidate->actionType !== 'review_growth_approval' || $candidate->targetLocationId === null) {
                $remaining->push($candidate);

                continue;
            }

            $location = Location::query()->find($candidate->targetLocationId);
            $decision = app(GreplioAutonomyPolicyService::class)->decide(
                $tenant,
                $location,
                GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
                ['resource_type' => 'review_request_campaign', 'resource_id' => $candidate->targetResourceId, 'planned_count' => 1],
            );

            if ($decision['execution_decision'] === GreplioExecutionDecision::ALLOWED_AUTO_EXECUTION) {
                $handled++;

                continue;
            }

            $remaining->push($candidate);
        }

        $recentFailures = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('event_type', GreplioTrustEventType::FAILED)
            ->where('actor_type', GreplioTrustActorType::GREPLIO)
            ->where('occurred_at', '>=', now()->subHours(24))
            ->orderByDesc('id')
            ->first();

        if ($recentFailures !== null) {
            $location = $recentFailures->location_id === null ? null : Location::query()->find($recentFailures->location_id);
            $remaining->push(new GreplioNextBestActionCandidate(
                sourceManager: 'autonomy',
                actionOwner: 'autonomy',
                actionType: 'autonomy_exception',
                reasonCode: 'autonomous_action_failed',
                title: 'Automatic action needs attention',
                summary: __('An automatic :action failed and may need your attention.', ['action' => str_replace('_', ' ', (string) $recentFailures->action_type)]),
                priorityClass: self::PRIORITY_REVIEW_PREPARED_WORK,
                businessImpactType: 'automation_health',
                urgency: 45,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: false,
                blocksExistingValue: false,
                targetLocationId: $location?->id,
                targetLocationName: $location?->name,
                targetResourceType: 'greplio_trust_record',
                targetResourceId: (int) $recentFailures->id,
                deepLink: 'trust_activity',
                freshness: 'current',
                observedAt: $recentFailures->occurred_at?->toDateTimeString(),
                stableKey: 'autonomy:exception',
                sourceEvidenceFingerprint: null,
                whyNow: __('A failed automatic action should be reviewed; it never outranks customer-risk work.'),
            ));
        }

        return [$remaining, $handled];
    }

    /**
     * Step 11A — operations candidates.
     *
     * Unassigned important actions and overdue actions can become human NBA.
     * Assigned, on-track actions are handled by Greplio reminders and are NOT
     * surfaced as tasks. Reputation risk still outranks operations.
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function operationsCandidates(Tenant $tenant, array $locationIds): array
    {
        $candidates = [];

        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->whereIn('status', ['open', 'in_progress', 'overdue'])
            ->with('location')
            ->get();

        $unassigned = $tasks->filter(fn (ReputationTask $task): bool => $task->assigned_to_user_id === null)
            ->sortByDesc('due_at')
            ->first();
        if ($unassigned !== null) {
            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'operations',
                actionOwner: 'operations',
                actionType: 'assign_operational_action',
                reasonCode: 'operational_action_needs_assignment',
                title: 'Assign an operational action',
                summary: __(':location has an operational action that needs an owner.', ['location' => $unassigned->location?->name ?? __('this location')]),
                priorityClass: self::PRIORITY_REVIEW_PREPARED_WORK,
                businessImpactType: 'operations',
                urgency: 40,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: true,
                blocksExistingValue: false,
                targetLocationId: (int) $unassigned->location_id,
                targetLocationName: $unassigned->location?->name,
                targetResourceType: 'reputation_task',
                targetResourceId: (int) $unassigned->id,
                deepLink: 'growth_and_issues',
                freshness: 'current',
                observedAt: $unassigned->due_at?->toDateTimeString(),
                stableKey: 'operations:unassigned:'.$unassigned->id,
                sourceEvidenceFingerprint: null,
                whyNow: __('Prepared operational work needs an owner; it never outranks customer-risk work.'),
            );
        }

        $overdue = $tasks->filter(fn (ReputationTask $task): bool => $task->status === 'overdue')
            ->sortByDesc('due_at')
            ->first();
        if ($overdue !== null && $unassigned?->id !== $overdue->id) {
            $candidates[] = new GreplioNextBestActionCandidate(
                sourceManager: 'operations',
                actionOwner: 'operations',
                actionType: 'operational_action_overdue',
                reasonCode: 'operational_action_overdue',
                title: 'Overdue operational action',
                summary: __('An operational action for :location is overdue.', ['location' => $overdue->location?->name ?? __('this location')]),
                priorityClass: self::PRIORITY_REVIEW_PREPARED_WORK,
                businessImpactType: 'operations',
                urgency: 45,
                needsHuman: true,
                greplioAlreadyHandling: false,
                preparedWorkExists: true,
                blocksExistingValue: false,
                targetLocationId: (int) $overdue->location_id,
                targetLocationName: $overdue->location?->name,
                targetResourceType: 'reputation_task',
                targetResourceId: (int) $overdue->id,
                deepLink: 'growth_and_issues',
                freshness: 'current',
                observedAt: $overdue->due_at?->toDateTimeString(),
                stableKey: 'operations:overdue:'.$overdue->id,
                sourceEvidenceFingerprint: null,
                whyNow: __('Overdue operational work needs attention; it never outranks customer-risk work.'),
            );
        }

        return $candidates;
    }

    /**
     * Step 12A — go-live setup blockers can become NBA only when
     * appropriate (e.g., a new portfolio with no connected locations).
     * Reputation risk always outranks optional setup work.
     *
     * @param  array<int, int>  $locationIds
     * @return array<int, GreplioNextBestActionCandidate>
     */
    private function setupCandidates(Tenant $tenant, array $locationIds): array
    {
        // Conservative default: setup blockers surface on the Setup & Go-Live
        // page and HQ readiness; NBA integration is opt-in so established
        // priority behavior is never distorted.
        if (! (bool) config('services.greplio.go_live.nba_setup_candidates', false)) {
            return [];
        }

        if ($locationIds === []) {
            return [];
        }

        // Setup blockers are NBA-worthy only for genuinely fresh portfolios;
        // established tenants must never have their canonical priority
        // distorted by setup work.
        $hasActivity = Review::query()->where('tenant_id', $tenant->id)->exists()
            || ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->exists()
            || BusinessIssue::query()->where('tenant_id', $tenant->id)->exists()
            || ReputationTask::query()->where('tenant_id', $tenant->id)->exists();
        if ($hasActivity || $tenant->go_live_state !== null) {
            return [];
        }

        $readiness = app(GreplioGoLiveReadinessService::class)->tenantReadiness($tenant, $locationIds);
        $connectedLocations = collect($readiness['locations'])
            ->filter(fn (array $row): bool => $row['dimensions']['google_connection']['state'] === GreplioReadinessState::READY)
            ->count();

        if ($connectedLocations > 0) {
            return [];
        }

        $first = collect($readiness['locations'])->first();
        if ($first === null) {
            return [];
        }

        return [new GreplioNextBestActionCandidate(
            sourceManager: 'go_live',
            actionOwner: 'go_live',
            actionType: 'setup_google_connection',
            reasonCode: 'no_google_connection',
            title: 'Connect Google to go live',
            summary: __(':count location(s) are ready for setup but no Google connection exists yet.', ['count' => $readiness['total_locations']]),
            priorityClass: self::PRIORITY_FIX_FOUNDATIONAL_PROFILE_GAP,
            businessImpactType: 'foundation',
            urgency: 35,
            needsHuman: true,
            greplioAlreadyHandling: false,
            preparedWorkExists: false,
            blocksExistingValue: true,
            targetLocationId: (int) $first['location_id'],
            targetLocationName: (string) $first['location_name'],
            targetResourceType: 'go_live',
            targetResourceId: null,
            deepLink: 'setup_go_live',
            freshness: 'current',
            observedAt: null,
            stableKey: 'go_live:google_connection',
            sourceEvidenceFingerprint: null,
            whyNow: __('Connecting Google is foundational; it never outranks active customer-risk or reputation work.'),
        )];
    }

    /**
     * @param  Collection<int, GreplioNextBestActionCandidate>  $candidates
     * @return Collection<int, GreplioNextBestActionCandidate>
     */
    private function dedupe(Collection $candidates): Collection
    {
        $seen = [];

        return $candidates
            ->filter(function (GreplioNextBestActionCandidate $candidate) use (&$seen): bool {
                if (isset($seen[$candidate->stableKey])) {
                    return false;
                }

                $seen[$candidate->stableKey] = true;

                return true;
            })
            ->values();
    }

    /**
     * Composite deterministic ordering key. Priority class dominates; within
     * the same class: prepared-value blockers first, then human-need, then
     * urgency (higher = more urgent). Stable sorts applied before this key
     * preserve oldest-first and stable-key ordering within ties.
     */
    private function sortKey(GreplioNextBestActionCandidate $candidate): int
    {
        return (self::PRIORITY_ORDER[$candidate->priorityClass] ?? 99) * 100000
            + ($candidate->blocksExistingValue ? 0 : 1) * 10000
            + ($candidate->needsHuman ? 0 : 1) * 1000
            + (1000 - $candidate->urgency);
    }

    private function whyWinner(?GreplioNextBestActionCandidate $winner, ?GreplioNextBestActionCandidate $runnerUp): ?string
    {
        if ($winner === null) {
            return null;
        }

        if ($runnerUp === null) {
            return __('Only one actionable candidate exists; it wins by default.');
        }

        if ($winner->priorityClass !== $runnerUp->priorityClass) {
            return __(':winner priority class outranks :runner priority class.', [
                'winner' => $this->priorityLabel($winner->priorityClass),
                'runner' => $this->priorityLabel($runnerUp->priorityClass),
            ]);
        }

        return __('Both candidates share the same priority class; deterministic tie-breaking (prepared-value blocker, human need, urgency, oldest first) selected :title.', ['title' => $winner->title]);
    }

    private function priorityLabel(string $priorityClass): string
    {
        return match ($priorityClass) {
            self::PRIORITY_PROTECT_CUSTOMER_REPUTATION => 'protecting customer reputation',
            self::PRIORITY_UNBLOCK_PREPARED_VALUE => 'unblocking prepared value',
            self::PRIORITY_RESPOND_TO_ACTIVE_CUSTOMER_NEED => 'responding to an active customer need',
            self::PRIORITY_REVIEW_PREPARED_WORK => 'reviewing prepared work',
            self::PRIORITY_FIX_FOUNDATIONAL_PROFILE_GAP => 'fixing a foundational profile gap',
            self::PRIORITY_PURSUE_GROWTH_OPPORTUNITY => 'pursuing a growth opportunity',
            default => 'monitoring',
        };
    }

    /**
     * @param  array<int, int>  $locationIds
     * @param  array<int, int>  $reviewIds
     */
    private function locationOfMost(Tenant $tenant, array $locationIds, array $reviewIds): ?Location
    {
        if ($reviewIds === []) {
            return null;
        }

        $counts = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('id', $reviewIds)
            ->selectRaw('location_id, count(*) as total')
            ->groupBy('location_id')
            ->pluck('total', 'location_id')
            ->map(fn (mixed $count): int => (int) $count);

        $locationId = $this->mostAffectedLocationId($counts);

        return $locationId === null ? null : Location::query()->find($locationId);
    }

    /**
     * Deterministic most-affected location: highest count, then lowest
     * location id (never DB row order).
     *
     * @param  Collection<int, int>  $counts  location_id => count
     */
    private function mostAffectedLocationId(Collection $counts): ?int
    {
        if ($counts->isEmpty()) {
            return null;
        }

        $max = $counts->max();

        return $counts
            ->filter(fn (int $count): bool => $count === $max)
            ->keys()
            ->sort()
            ->first();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int<1, max>>
     */
    private function reviewsWithPendingDrafts(Tenant $tenant, array $locationIds): Collection
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
            ->pluck('review_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();
    }

    private function dateTimeOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->toDateTimeString();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, ReviewReplyDraft>
     */
    private function pendingReplyDrafts(Tenant $tenant, array $locationIds): Collection
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
            ->orderBy('created_at')
            ->get();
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

    private function hasGoogleDestination(Location $location): bool
    {
        try {
            app(LocationSocialDestinationResolver::class)
                ->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
