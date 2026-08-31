<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\LocationStatus;
use App\Dto\LocalVisibilityOrigin;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\GoogleProfileHealthService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 4B.1 — deterministic Competitor + Local Visibility Manager decision
 * layer.
 *
 * This service ONLY decides from STORED Step 4A/4A.1/4A.2 observations and
 * existing Greplio facts. It never calls DataForSEO, never calls an LLM,
 * never performs a web search, and never writes to a provider. It chooses AT
 * MOST ONE highest-priority visibility opportunity per location, explains it
 * without causal SEO claims, names relevant current competitors, compares
 * only supported factual differences, and either identifies a conservative
 * controllable difference or honestly says there is none.
 *
 * This is the decision contract that Step 4B.2 will later hand to bounded AI
 * explanation; the AI will not choose competitors, invent measurements,
 * change the priority term, or claim ranking causation.
 */
class LocalVisibilityManagerDecisionService
{
    public const STATE_HEALTHY = 'healthy';

    public const STATE_OPPORTUNITY = 'opportunity';

    public const STATE_NEEDS_ATTENTION = 'needs_attention';

    public const STATE_INSUFFICIENT_DATA = 'insufficient_data';

    public const FRESHNESS_CURRENT = 'current';

    public const FRESHNESS_STALE = 'stale';

    public const FRESHNESS_INSUFFICIENT = 'insufficient';

    public const REASON_MARKET_NOT_FOUND = 'market_not_found';

    public const REASON_STRONG_NEAR_WEAK_MARKET = 'strong_near_weak_market';

    public const REASON_MARKET_DECLINING = 'market_declining';

    public const REASON_MODERATE_MARKET_GAP = 'moderate_market_gap';

    public const REASON_STRONG_BOTH = 'strong_both';

    public const REASON_INSUFFICIENT_HISTORY = 'insufficient_history';

    public const REASON_INSUFFICIENT_DATA = 'insufficient_data';

    public const RECOMMENDATION_MONITOR = 'monitor';

    public const RECOMMENDATION_REVIEW_GROWTH_OPPORTUNITY = 'review_growth_opportunity';

    public const RECOMMENDATION_PROFILE_COMPLETENESS_OPPORTUNITY = 'profile_completeness_opportunity';

    public const RECOMMENDATION_CONTENT_RELEVANCE_OPPORTUNITY = 'content_relevance_opportunity';

    public const RECOMMENDATION_CATEGORY_REVIEW_REQUIRED = 'category_review_required';

    public const RECOMMENDATION_NO_CLEAR_ACTION = 'no_clear_action';

    /**
     * Severity order used to pick the ONE highest-priority term
     * (lower = higher priority). Documented product heuristics, NOT
     * Google-defined ranking categories:
     * A market_not_found > B strong_near_weak_market > C market_declining >
     * D moderate_market_gap > E strong_both > insufficient.
     */
    private const SEVERITY = [
        self::REASON_MARKET_NOT_FOUND => 1,
        self::REASON_STRONG_NEAR_WEAK_MARKET => 2,
        self::REASON_MARKET_DECLINING => 3,
        self::REASON_MODERATE_MARKET_GAP => 4,
        self::REASON_STRONG_BOTH => 5,
        self::REASON_INSUFFICIENT_HISTORY => 6,
        self::REASON_INSUFFICIENT_DATA => 7,
    ];

    /**
     * Provenance bonus applied after severity: a primary-category query is
     * preferred over a broader explicit term within the same severity
     * class, but a huge broad-market weakness is never hidden behind a
     * weaker primary term (severity class dominates).
     */
    private const PROVENANCE_BONUS = [
        LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY => 3,
        LocationVisibilityTerm::SOURCE_GREPLIO_ADDITIONAL_CATEGORY => 2,
        LocationVisibilityTerm::SOURCE_LOCATION_NAME => 2,
        LocationVisibilityTerm::SOURCE_VERIFIED_SERVICE => 1,
        LocationVisibilityTerm::SOURCE_CUSTOMER_FACT => 1,
        LocationVisibilityTerm::SOURCE_EXPLICIT => 0,
    ];

    /** Thresholds: near <= 3 and market <= 10 are "strong" (see 4A.2). */
    private const NEAR_STRONG = 3;

    private const MARKET_STRONG = 10;

    /** A rating difference below this is never described as meaningful. */
    private const RATING_DIFFERENCE_SIGNIFICANT = 0.5;

    /** A review gap must be substantial AND relative before being surfaced. */
    private const REVIEW_GAP_ABSOLUTE = 100;

    private const REVIEW_GAP_RELATIVE = 1.5;

    private const MAX_RELEVANT_COMPETITORS = 3;

    public function __construct(
        private readonly LocationVisibilityTermService $termService,
        private readonly LocalVisibilityEvidenceService $evidence,
        private readonly LocationAccessService $locationAccess,
    ) {}

    /**
     * Manager briefing for the Local Visibility page.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function briefFor(Tenant $tenant, User $user, array $locationIds): array
    {
        $decisions = $this->decisionsForLocations($tenant, $locationIds);

        return [
            'decisions' => $decisions->values()->all(),
            'locations_with_sufficient_data' => $decisions
                ->filter(fn (array $row): bool => $row['state'] !== self::STATE_INSUFFICIENT_DATA)
                ->count(),
            'weekly_enabled' => (bool) config('services.greplio.local_visibility.enabled', false),
            'empty' => $decisions->isEmpty(),
        ];
    }

    /**
     * One per-location manager decision row.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function decisionsForLocations(Tenant $tenant, array $locationIds): Collection
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name')
            ->get();

        return $locations
            ->map(fn (Location $location): array => $this->decisionFor($location))
            ->sortByDesc(fn (array $row): int => $row['state'] === self::STATE_NEEDS_ATTENTION ? 3 : ($row['state'] === self::STATE_OPPORTUNITY ? 2 : ($row['state'] === self::STATE_HEALTHY ? 1 : 0)))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function decisionFor(Location $location): array
    {
        $terms = $this->termService->activeTerms($location);
        $insufficient = $this->insufficientDecision($location);

        if ($terms->isEmpty()) {
            return $insufficient;
        }

        $candidates = $terms
            ->map(fn (LocationVisibilityTerm $term): array => $this->termCandidate($location, $term))
            ->filter(fn (array $candidate): bool => $candidate['observed'])
            ->values();

        if ($candidates->isEmpty()) {
            return $insufficient;
        }

        $chosen = $candidates
            ->sortBy(fn (array $row): int => $row['severity'] * 10000
                + (10 - $row['provenance_bonus']) * 100
                + $row['term_id'])
            ->first();

        /** @var LocationVisibilityTerm|null $chosenTerm */
        $chosenTerm = $terms->firstWhere('id', $chosen['term_id']);

        if ($chosenTerm === null) {
            return $insufficient;
        }

        $freshness = $this->freshnessFor($location, $chosenTerm);
        $state = $this->stateFor($chosen['reason_code'], $freshness);
        $competitors = $this->relevantCompetitors($location, $chosenTerm, $terms);
        $ownFacts = $this->ownFacts($location);
        $controllable = $this->controllableDifferences($location, $chosenTerm, $chosen, $ownFacts, $competitors);
        $recommendation = $this->recommendation(
            $state,
            $chosen['reason_code'],
            $controllable,
            (string) ($chosen['intent_class'] ?? ''),
            (string) $chosenTerm->source_type,
        );
        $findings = $this->findings($location, $candidates, $chosen);
        $strongComparisonQueries = $candidates
            ->filter(fn (array $row): bool => $row['reason_code'] === self::REASON_STRONG_BOTH)
            ->pluck('term')
            ->values()
            ->all();

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'state' => $state,
            'observation_freshness' => $freshness,
            'priority_query' => (string) $chosenTerm->term,
            'priority_reason_code' => $chosen['reason_code'],
            'priority_reason' => $this->reasonText($chosen['reason_code']),
            'near_position' => $chosen['near_position'],
            'market_position' => $chosen['market_position'],
            'position_gap' => $chosen['position_gap'],
            'near_trend' => $chosen['near_trend'],
            'market_trend' => $chosen['market_trend'],
            'previous_market_position' => $chosen['previous_market_position'],
            'observed_at' => $chosen['observed_at'],
            'relevant_competitors' => $competitors,
            'controllable_differences' => $controllable,
            'recommendation_type' => $recommendation['type'],
            'recommendation_text' => $recommendation['text'],
            'can_greplio_prepare_action' => $recommendation['can_prepare'],
            'future_action_type' => $recommendation['future_action_type'],
            'needs_human' => $recommendation['needs_human'],
            'findings' => $findings,
            'strong_comparison_queries' => $strongComparisonQueries,
            'why_it_matters' => $this->whyItMatters($location, $chosen),
            'what_happens_next' => $this->whatHappensNext(),
            'evidence_packet' => $this->evidencePacket($location, $chosenTerm, $chosen, $ownFacts, $competitors),
        ];
    }

    /**
     * One deterministic dashboard signal across the tenant's accessible
     * locations, or null when no meaningful, current visibility signal
     * exists. At most one signal is ever returned.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>|null
     */
    public function dashboardSignal(Tenant $tenant, User $user, array $locationIds): ?array
    {
        $accessible = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        $locationIds = array_values(array_intersect($locationIds, $accessible));
        $decisions = $this->decisionsForLocations($tenant, $locationIds)
            ->filter(fn (array $row): bool => in_array($row['priority_reason_code'], [
                self::REASON_MARKET_NOT_FOUND,
                self::REASON_STRONG_NEAR_WEAK_MARKET,
                self::REASON_MARKET_DECLINING,
                self::REASON_MODERATE_MARKET_GAP,
            ], true))
            ->filter(fn (array $row): bool => $row['observation_freshness'] === self::FRESHNESS_CURRENT)
            ->sortBy(fn (array $row): int => self::SEVERITY[$row['priority_reason_code']] ?? 99)
            ->first();

        if ($decisions === null) {
            return null;
        }

        return [
            'key' => 'local_visibility',
            'title' => __('Broader local visibility is weaker for :query', ['query' => $decisions['priority_query']]),
            'text' => __('#:market at the market reference vs #:near near your location.', [
                'market' => $decisions['market_position'] ?? '—',
                'near' => $decisions['near_position'] ?? '—',
            ]),
            'link' => 'local_visibility',
            'tone' => 'info',
            'location_id' => $decisions['location_id'],
            'priority_query' => $decisions['priority_query'],
            'priority_reason_code' => $decisions['priority_reason_code'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function termCandidate(Location $location, LocationVisibilityTerm $term): array
    {
        $gap = $this->evidence->positionGap($location, $term);
        $near = $gap['near_position'];
        $market = $gap['market_position'];
        $nearTrend = $this->evidence->trendFor(
            $location,
            $term,
            LocalVisibilityOrigin::ROLE_NEAR_PREMISES,
            LocalVisibilityOrigin::TYPE_COORDINATE,
        );
        $marketTrend = $this->evidence->trendFor(
            $location,
            $term,
            LocalVisibilityOrigin::ROLE_MARKET_REFERENCE,
            LocalVisibilityOrigin::TYPE_LOCATION_NAME,
        );
        $marketSnapshot = $this->evidence->latestObservedSnapshot($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE);
        $nearSnapshot = $this->evidence->latestObservedSnapshot($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $previousMarket = $this->previousMarketPosition($location, $term, $marketSnapshot);

        $reasonCode = $this->reasonCodeFor($near, $market, $marketTrend, $marketSnapshot, $nearSnapshot);

        return [
            'term_id' => (int) $term->id,
            'term' => (string) $term->term,
            'provenance' => (string) $term->source_type,
            'provenance_text' => is_array($term->metadata) ? (string) ($term->metadata['provenance'] ?? '') : '',
            'provenance_bonus' => self::PROVENANCE_BONUS[$term->source_type] ?? 0,
            'intent_class' => is_array($term->metadata) ? ($term->metadata['intent_class'] ?? null) : null,
            'near_position' => $near,
            'market_position' => $market,
            'position_gap' => $gap['position_gap'],
            'near_trend' => $nearTrend,
            'market_trend' => $marketTrend,
            'previous_market_position' => $previousMarket,
            'observed_at' => $this->dateTimeOrNull($marketSnapshot?->searched_at)
                ?? $this->dateTimeOrNull($nearSnapshot?->searched_at),
            'reason_code' => $reasonCode,
            'severity' => self::SEVERITY[$reasonCode] ?? 99,
            'observed' => $nearSnapshot !== null || $marketSnapshot !== null,
            'state' => $gap['state'],
        ];
    }

    private function reasonCodeFor(
        ?int $near,
        ?int $market,
        string $marketTrend,
        ?LocationVisibilitySnapshot $marketSnapshot,
        ?LocationVisibilitySnapshot $nearSnapshot,
    ): string {
        if ($marketSnapshot === null && $nearSnapshot === null) {
            return self::REASON_INSUFFICIENT_DATA;
        }

        // One origin alone cannot support a dual-origin comparison.
        if ($marketSnapshot === null || $nearSnapshot === null) {
            return self::REASON_INSUFFICIENT_DATA;
        }

        if ($marketSnapshot !== null && $market === null) {
            return self::REASON_MARKET_NOT_FOUND;
        }

        if ($near !== null && $market !== null && $near <= self::NEAR_STRONG && $market > self::MARKET_STRONG) {
            return self::REASON_STRONG_NEAR_WEAK_MARKET;
        }

        if ($market !== null && $marketTrend === LocalVisibilityEvidenceService::TREND_DOWN && $market > self::NEAR_STRONG) {
            return self::REASON_MARKET_DECLINING;
        }

        if ($market !== null && $market >= 4 && $market <= self::MARKET_STRONG) {
            return self::REASON_MODERATE_MARKET_GAP;
        }

        if ($near !== null && $market !== null && $near <= self::NEAR_STRONG && $market <= self::MARKET_STRONG) {
            return self::REASON_STRONG_BOTH;
        }

        if ($market !== null && $market <= self::NEAR_STRONG) {
            return self::REASON_STRONG_BOTH;
        }

        return self::REASON_INSUFFICIENT_HISTORY;
    }

    private function stateFor(string $reasonCode, string $freshness): string
    {
        if ($freshness === self::FRESHNESS_INSUFFICIENT || $reasonCode === self::REASON_INSUFFICIENT_DATA) {
            return self::STATE_INSUFFICIENT_DATA;
        }

        return match ($reasonCode) {
            self::REASON_MARKET_NOT_FOUND => self::STATE_NEEDS_ATTENTION,
            self::REASON_STRONG_BOTH => self::STATE_HEALTHY,
            default => self::STATE_OPPORTUNITY,
        };
    }

    private function freshnessFor(Location $location, LocationVisibilityTerm $term): string
    {
        $latest = $this->evidence->latestSnapshot($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE)
            ?? $this->evidence->latestSnapshot($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES);

        if ($latest === null || $latest->searched_at === null) {
            return self::FRESHNESS_INSUFFICIENT;
        }

        $cadenceDays = max(1, (int) config('services.greplio.local_visibility.refresh_cadence_days', 7));

        return Carbon::parse($latest->searched_at)->gte(now()->subDays($cadenceDays))
            ? self::FRESHNESS_CURRENT
            : self::FRESHNESS_STALE;
    }

    private function previousMarketPosition(Location $location, LocationVisibilityTerm $term, ?LocationVisibilitySnapshot $marketSnapshot): ?int
    {
        if ($marketSnapshot === null) {
            return null;
        }

        $previous = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->where('metadata->origin_role', LocalVisibilityOrigin::ROLE_MARKET_REFERENCE)
            ->whereIn('status', [LocationVisibilitySnapshot::STATUS_SUCCESS, LocationVisibilitySnapshot::STATUS_EMPTY])
            ->where('searched_at', '<', $marketSnapshot->searched_at)
            ->latest('searched_at')
            ->first();

        return $previous?->target_found ? (int) $previous->target_position : null;
    }

    private function dateTimeOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->toDateTimeString();
    }

    /**
     * @param  Collection<int, LocationVisibilityTerm>  $activeTerms
     * @return array<int, array<string, mixed>>
     */
    private function relevantCompetitors(Location $location, LocationVisibilityTerm $term, Collection $activeTerms): array
    {
        $marketSnapshot = $this->evidence->latestObservedSnapshot($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE);

        if ($marketSnapshot === null) {
            return [];
        }

        $recurrenceMap = $this->currentRecurrenceMap($location, $activeTerms);

        $results = LocationVisibilityResult::query()
            ->where('snapshot_id', $marketSnapshot->id)
            ->where('is_target', false)
            ->orderBy('position')
            ->get();

        return $results
            ->take(self::MAX_RELEVANT_COMPETITORS)
            ->map(function (LocationVisibilityResult $result) use ($recurrenceMap): array {
                $key = $this->resultBusinessKey($result);

                return [
                    'business_name' => (string) $result->business_name,
                    'place_id' => $result->place_id,
                    'market_observed_position' => (int) $result->position,
                    'near_observed_position' => null,
                    'current_tracked_term_recurrence' => (int) ($recurrenceMap[$key] ?? 0),
                    'rating' => $result->rating_value !== null ? (float) $result->rating_value : null,
                    'review_count' => $result->votes_count !== null ? (int) $result->votes_count : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * business identity => count of current active terms (near OR market
     * latest observed snapshot) where the business appears.
     *
     * @param  Collection<int, LocationVisibilityTerm>  $activeTerms
     * @return array<string, int>
     */
    private function currentRecurrenceMap(Location $location, Collection $activeTerms): array
    {
        $termIdsByKey = [];

        foreach ($activeTerms as $term) {
            foreach ([
                LocalVisibilityOrigin::ROLE_NEAR_PREMISES,
                LocalVisibilityOrigin::ROLE_MARKET_REFERENCE,
            ] as $role) {
                $snapshot = $this->evidence->latestObservedSnapshot($location, $term, $role);
                if ($snapshot === null) {
                    continue;
                }

                foreach (LocationVisibilityResult::query()
                    ->where('snapshot_id', $snapshot->id)
                    ->where('is_target', false)
                    ->get() as $result) {
                    $key = $this->resultBusinessKey($result);
                    $termIdsByKey[$key][(int) $term->id] = true;
                }
            }
        }

        return array_map('count', $termIdsByKey);
    }

    private function resultBusinessKey(LocationVisibilityResult $result): string
    {
        if (filled($result->place_id)) {
            return 'place:'.strtolower((string) $result->place_id);
        }

        if (filled($result->feature_id)) {
            return 'feature:'.strtolower((string) $result->feature_id);
        }

        return 'name:'.strtolower((string) $result->business_name);
    }

    /**
     * @return array<string, mixed>
     */
    private function ownFacts(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $seo = LocationSeoSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        return [
            'has_profile' => $snapshot !== null,
            'rating' => $snapshot?->rating,
            'review_count' => $snapshot?->review_count,
            'primary_category' => $snapshot?->primary_category,
            'additional_categories' => is_array($snapshot?->additional_categories) ? $snapshot->additional_categories : [],
            'website' => $snapshot?->website,
            'phone' => $snapshot?->phone,
            'work_hours' => $snapshot?->work_hours,
            'description' => $snapshot?->description,
            'days_since_latest_post' => $seo?->days_since_latest_post,
            'posts_count' => $seo?->posts_count,
        ];
    }

    /**
     * @param  array<string, mixed>  $chosen
     * @param  array<string, mixed>  $ownFacts
     * @param  array<int, array<string, mixed>>  $competitors
     * @return array<int, array<string, mixed>>
     */
    private function controllableDifferences(Location $location, LocationVisibilityTerm $term, array $chosen, array $ownFacts, array $competitors): array
    {
        $differences = [];

        foreach ($competitors as $competitor) {
            $reviewCount = $competitor['review_count'];
            $rating = $competitor['rating'];
            $ownReviews = $ownFacts['review_count'];
            $ownRating = $ownFacts['rating'];

            if ($reviewCount !== null && $ownReviews !== null) {
                $differences[] = [
                    'type' => 'review_count_difference',
                    'competitor' => $competitor['business_name'],
                    'our_business' => (int) $ownReviews,
                    'competitor_value' => $reviewCount,
                    'difference' => (int) $ownReviews - $reviewCount,
                ];
            }

            if ($rating !== null && $ownRating !== null) {
                $difference = round((float) $ownRating - (float) $rating, 1);
                $differences[] = [
                    'type' => 'rating_difference',
                    'competitor' => $competitor['business_name'],
                    'our_business' => (float) $ownRating,
                    'competitor_value' => (float) $rating,
                    'difference' => $difference,
                    // Tiny rating deltas are never described as meaningful.
                    'significant' => abs($difference) >= self::RATING_DIFFERENCE_SIGNIFICANT,
                ];
            }

            $differences[] = [
                'type' => 'market_position_difference',
                'competitor' => $competitor['business_name'],
                'our_business' => $chosen['market_position'],
                'competitor_value' => $competitor['market_observed_position'],
                'difference' => $chosen['market_position'] !== null
                    ? $competitor['market_observed_position'] - (int) $chosen['market_position']
                    : null,
            ];
        }

        $profileGaps = $this->profileCompletenessGaps($ownFacts);
        if ($profileGaps !== []) {
            $differences[] = [
                'type' => 'profile_completeness_difference',
                'missing_fields' => $profileGaps,
            ];
        }

        $cadenceStale = $ownFacts['days_since_latest_post'] !== null
            && (int) $ownFacts['days_since_latest_post'] >= GoogleProfileHealthService::CADENCE_DAYS_THRESHOLD;
        if ($cadenceStale) {
            $differences[] = [
                'type' => 'posting_cadence_difference',
                'days_since_latest_post' => (int) $ownFacts['days_since_latest_post'],
            ];
        }

        $categoryMissing = ($ownFacts['has_profile'] ?? false) === true
            && blank((string) ($ownFacts['primary_category'] ?? ''));
        if ($categoryMissing) {
            $differences[] = [
                'type' => 'category_completeness_difference',
            ];
        }

        return $differences;
    }

    /**
     * @param  array<string, mixed>  $ownFacts
     * @return array<int, string>
     */
    private function profileCompletenessGaps(array $ownFacts): array
    {
        if (($ownFacts['has_profile'] ?? false) !== true) {
            return [];
        }

        $gaps = [];

        foreach ([
            'website' => 'website',
            'phone' => 'phone',
            'work_hours' => 'hours',
            'description' => 'description',
        ] as $key => $label) {
            if (blank($ownFacts[$key] ?? null)) {
                $gaps[] = $label;
            }
        }

        return $gaps;
    }

    /**
     * @param  array<string, mixed>  $controllable
     * @return array{type: string, text: string, can_prepare: bool, future_action_type: ?string, needs_human: bool}
     */
    private function recommendation(
        string $state,
        string $reasonCode,
        array $controllable,
        string $priorityIntent,
        string $prioritySource,
    ): array {
        $types = collect($controllable)->pluck('type');

        if ($types->contains('category_completeness_difference')) {
            return [
                'type' => self::RECOMMENDATION_CATEGORY_REVIEW_REQUIRED,
                'text' => __('Greplio does not have your primary Google category yet. Review your Google category data before deeper visibility work.'),
                'can_prepare' => false,
                'future_action_type' => null,
                'needs_human' => true,
            ];
        }

        if ($types->contains('profile_completeness_difference')) {
            return [
                'type' => self::RECOMMENDATION_PROFILE_COMPLETENESS_OPPORTUNITY,
                'text' => __('Your Google profile is missing core fields that appear in these local results. Completing them is one controllable area worth strengthening.'),
                'can_prepare' => true,
                'future_action_type' => 'profile_change',
                'needs_human' => false,
            ];
        }

        $reviewGap = collect($controllable)->first(fn (array $row): bool => $row['type'] === 'review_count_difference'
            && $row['difference'] < 0
            && abs($row['difference']) >= self::REVIEW_GAP_ABSOLUTE
            && $row['competitor_value'] >= $row['our_business'] * self::REVIEW_GAP_RELATIVE);

        if ($reviewGap !== null) {
            return [
                'type' => self::RECOMMENDATION_REVIEW_GROWTH_OPPORTUNITY,
                'text' => __('Review growth is one controllable area worth strengthening — :competitor consistently appears in these results with substantially more reviews.', ['competitor' => $reviewGap['competitor']]),
                'can_prepare' => true,
                'future_action_type' => 'review_growth',
                'needs_human' => false,
            ];
        }

        if ($state === self::STATE_HEALTHY) {
            return [
                'type' => self::RECOMMENDATION_MONITOR,
                'text' => __('All measured searches are strong; keep monitoring weekly for meaningful changes.'),
                'can_prepare' => false,
                'future_action_type' => null,
                'needs_human' => false,
            ];
        }

        $contentRelevantIntent = $priorityIntent === LocationVisibilityTermService::INTENT_GENERIC_MARKET
            || $prioritySource === LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY;

        if ($types->contains('posting_cadence_difference')
            && $reasonCode !== self::REASON_STRONG_BOTH
            && $contentRelevantIntent) {
            return [
                'type' => self::RECOMMENDATION_CONTENT_RELEVANCE_OPPORTUNITY,
                'text' => __('Your supported category is under-represented in recent content. Greplio can prepare grounded content through the Content Manager in a later step — this is an opportunity, not a ranking guarantee.'),
                'can_prepare' => true,
                'future_action_type' => 'content_preparation',
                'needs_human' => false,
            ];
        }

        return [
            'type' => self::RECOMMENDATION_NO_CLEAR_ACTION,
            'text' => __('Keep monitoring this search — Greplio does not yet see a clear controllable difference worth acting on.'),
            'can_prepare' => false,
            'future_action_type' => null,
            'needs_human' => false,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $chosen
     * @return array<int, string>
     */
    private function findings(Location $location, Collection $candidates, array $chosen): array
    {
        $findings = [];
        $strongCount = $candidates
            ->filter(fn (array $row): bool => $row['reason_code'] === self::REASON_STRONG_BOTH)
            ->count();

        if ($chosen['reason_code'] === self::REASON_STRONG_BOTH) {
            $findings[] = __('All measured searches for :location are strong at both origins.', ['location' => $location->name]);
        } else {
            $findings[] = __('Your ":query" visibility is much weaker away from the venue: #:near near your location vs #:market at the market reference.', [
                'query' => $chosen['term'],
                'near' => $chosen['near_position'] ?? '—',
                'market' => $chosen['market_position'] ?? '—',
            ]);

            if ($chosen['market_trend'] === LocalVisibilityEvidenceService::TREND_DOWN && $chosen['previous_market_position'] !== null) {
                $findings[] = __('That market-reference position moved from #:previous to #:current.', [
                    'previous' => $chosen['previous_market_position'],
                    'current' => $chosen['market_position'] ?? '—',
                ]);
            }
        }

        if ($strongCount > 0 && $chosen['reason_code'] !== self::REASON_STRONG_BOTH) {
            $findings[] = trans_choice('{1} One other measured search is strong at both origins.|[2,*] :count other measured searches are strong at both origins.', $strongCount, ['count' => $strongCount]);
        }

        return array_slice($findings, 0, 3);
    }

    /**
     * @param  array<string, mixed>  $chosen
     */
    private function whyItMatters(Location $location, array $chosen): string
    {
        if ($chosen['reason_code'] === self::REASON_STRONG_BOTH) {
            return __('Customers searching close to :location and across the broader market both find it easily.', ['location' => $location->name]);
        }

        return __('Customers already searching close to the venue can find you easily, while broader :market discovery is less consistent.', [
            'market' => (string) ($location->city ?: 'local'),
        ]);
    }

    private function whatHappensNext(): string
    {
        return (bool) config('services.greplio.local_visibility.enabled', false)
            ? __('Greplio will keep measuring these searches weekly and will flag meaningful changes.')
            : __('Weekly visibility measurement is not enabled for your workspace yet; Greplio measures these searches on demand.');
    }

    /**
     * @param  array<string, mixed>  $chosen
     * @param  array<string, mixed>  $ownFacts
     * @param  array<int, array<string, mixed>>  $competitors
     * @return array<string, mixed>
     */
    private function evidencePacket(Location $location, LocationVisibilityTerm $term, array $chosen, array $ownFacts, array $competitors): array
    {
        return [
            'query' => (string) $term->term,
            'query_provenance' => $chosen['provenance_text'] !== ''
                ? $chosen['provenance_text']
                : (string) $chosen['provenance'],
            'query_priority' => $chosen['provenance_bonus'],
            'near_position' => $chosen['near_position'],
            'market_position' => $chosen['market_position'],
            'position_gap' => $chosen['position_gap'],
            'near_trend' => $chosen['near_trend'],
            'market_trend' => $chosen['market_trend'],
            'previous_market_position' => $chosen['previous_market_position'],
            'observed_at' => $chosen['observed_at'],
            'our_rating' => $ownFacts['rating'],
            'our_review_count' => $ownFacts['review_count'],
            'top_relevant_competitors' => $competitors,
        ];
    }

    private function reasonText(string $reasonCode): string
    {
        return match ($reasonCode) {
            self::REASON_MARKET_NOT_FOUND => __('Not found in the market-reference sample.'),
            self::REASON_STRONG_NEAR_WEAK_MARKET => __('Strong near your location but much weaker at the market reference.'),
            self::REASON_MARKET_DECLINING => __('Market-reference position is declining.'),
            self::REASON_MODERATE_MARKET_GAP => __('Moderate gap between near and market-reference positions.'),
            self::REASON_STRONG_BOTH => __('Strong at both measured origins.'),
            self::REASON_INSUFFICIENT_HISTORY => __('Not enough comparable history yet.'),
            default => __('Not enough measured data yet.'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function insufficientDecision(Location $location): array
    {
        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'state' => self::STATE_INSUFFICIENT_DATA,
            'observation_freshness' => self::FRESHNESS_INSUFFICIENT,
            'priority_query' => null,
            'priority_reason_code' => self::REASON_INSUFFICIENT_DATA,
            'priority_reason' => __('Not enough measured visibility data yet.'),
            'near_position' => null,
            'market_position' => null,
            'position_gap' => null,
            'near_trend' => LocalVisibilityEvidenceService::TREND_INSUFFICIENT_HISTORY,
            'market_trend' => LocalVisibilityEvidenceService::TREND_INSUFFICIENT_HISTORY,
            'previous_market_position' => null,
            'observed_at' => null,
            'relevant_competitors' => [],
            'controllable_differences' => [],
            'recommendation_type' => self::RECOMMENDATION_NO_CLEAR_ACTION,
            'recommendation_text' => __('Visibility hasn\'t been measured enough to recommend anything yet.'),
            'can_greplio_prepare_action' => false,
            'future_action_type' => null,
            'needs_human' => false,
            'findings' => [__('Local visibility hasn\'t been measured enough for :location yet.', ['location' => $location->name])],
            'strong_comparison_queries' => [],
            'why_it_matters' => __('More measurements are needed before Greplio can compare near and market visibility.'),
            'what_happens_next' => $this->whatHappensNext(),
            'evidence_packet' => [],
        ];
    }
}
