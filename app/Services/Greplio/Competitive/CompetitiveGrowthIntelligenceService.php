<?php

namespace App\Services\Greplio\Competitive;

use App\Constants\CompetitiveGapType;
use App\Constants\CompetitivePriorityBand;
use App\Constants\CompetitiveQueryCluster;
use App\Constants\CompetitorImportance;
use App\Dto\LocalVisibilityOrigin;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityEvidenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 15A — Competitive Growth Intelligence V2.
 *
 * Consumes canonical visibility snapshots, decisions, competitor candidates,
 * and reputation facts. Deterministic; no provider calls on render; no
 * ranking-causation claims; no opaque score. Routes opportunities ONLY via
 * the existing Local Visibility Action Bridge into existing managers.
 */
class CompetitiveGrowthIntelligenceService
{
    public const MAX_PORTFOLIO_OPPORTUNITIES = 5;

    public const RATING_DIFFERENCE_MATERIAL = 0.2;

    public const REVIEW_VOLUME_RATIO_MATERIAL = 2.0;

    public function __construct(
        private readonly LocalVisibilityEvidenceService $evidence,
        private readonly LocalVisibilityManagerDecisionService $decisions,
        private readonly LocalVisibilityActionBridgeService $bridge,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function locationOpportunities(Tenant $tenant, Location $location, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $decision = $this->decisions->decisionFor($location);
        $terms = LocationVisibilityTerm::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('is_active', true)
            ->get();

        $opportunities = $terms
            ->map(function (LocationVisibilityTerm $term) use ($location, $now, $decision): ?array {
                $compare = $this->evidence->compare($location, $term);
                if (! $compare['near_premises_found'] && ! $compare['market_reference_found']) {
                    return null;
                }

                $nearTrend = $this->evidence->trendFor($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES, LocalVisibilityOrigin::TYPE_COORDINATE);
                $marketTrend = $this->evidence->trendFor($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE, LocalVisibilityOrigin::TYPE_LOCATION_NAME);
                $freshness = $this->freshness($location, $term, $now);
                $competitors = $this->competitorsForTerm($location, $term);
                $ownFacts = $this->ownFacts($location);
                $differences = $this->observableDifferences($ownFacts, $competitors);
                $isPriorityQuery = (string) ($decision['priority_query'] ?? '') === (string) $term->term;
                $gapType = $this->gapTypeFor($decision, $compare, $marketTrend, $competitors, $differences, $freshness, $isPriorityQuery);
                $routing = $this->bridge->routeFor($location, $decision, allowWrites: false);
                $actionState = (string) ($routing['action_state'] ?? $routing['state'] ?? '');
                $alreadyHandled = $actionState === LocalVisibilityActionBridgeService::STATE_ALREADY_HANDLED;

                return [
                    'location_id' => (int) $location->id,
                    'location_name' => (string) $location->name,
                    'query' => (string) $term->term,
                    'query_cluster' => $this->clusterFor($location, $term),
                    'near_position' => $compare['near_premises_position'],
                    'market_position' => $compare['market_reference_position'],
                    'position_gap' => $compare['position_delta'],
                    'near_trend' => $nearTrend,
                    'market_trend' => $marketTrend,
                    'gap_type' => $gapType,
                    'competitors' => $competitors,
                    'own_facts' => $ownFacts,
                    'observable_differences' => $differences,
                    'recommended_manager' => $routing['action_owner'] ?? null,
                    'actionability' => $actionState,
                    'already_handled' => $alreadyHandled,
                    'freshness' => $freshness,
                    'observed_at' => $this->latestObservedAt($location, $term),
                    'stable_key' => 'competitive:'.$location->id.':'.$term->id,
                    'priority_band' => $this->priorityBand($gapType, $actionState, $marketTrend, $differences),
                ];
            })
            ->filter()
            ->values();

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'opportunities' => $opportunities->all(),
            'priority_opportunity' => $opportunities
                ->sortBy(fn (array $row): int => $this->bandOrder($row['priority_band']))
                ->first(),
            'no_opaque_score' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function portfolioOpportunities(Tenant $tenant, array $locationIds): array
    {
        $opportunities = collect();
        foreach (Location::query()->where('tenant_id', $tenant->id)->whereIn('id', $locationIds)->where('status', 'active')->get() as $location) {
            $opportunities = $opportunities->merge($this->locationOpportunities($tenant, $location)['opportunities']);
        }

        $ranked = $opportunities
            ->sortBy(fn (array $row): int => $this->bandOrder($row['priority_band']))
            ->values();

        return [
            'top_opportunities' => $ranked->take(self::MAX_PORTFOLIO_OPPORTUNITIES)->values()->all(),
            'locations_tracked' => count($locationIds),
            'locations_with_fresh_visibility' => $this->freshLocationCount($tenant, $locationIds),
            'tracked_query_count' => LocationVisibilityTerm::query()->where('tenant_id', $tenant->id)->whereIn('location_id', $locationIds)->where('is_active', true)->count(),
            'competitors_observed' => count($this->competitorRecurrence($tenant, $locationIds)),
            'actionable_markets' => $ranked->filter(fn (array $row): bool => $row['gap_type'] !== CompetitiveGapType::NO_OBVIOUS_CONTROLLABLE_GAP
                && $row['gap_type'] !== CompetitiveGapType::INSUFFICIENT_DATA
                && $row['actionability'] !== LocalVisibilityActionBridgeService::STATE_ALREADY_HANDLED)->count(),
            'cross_location_patterns' => $this->crossLocationPatterns($tenant, $locationIds),
            'no_opaque_score' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array{
     *     business_key: string,
     *     name: string,
     *     place_id: mixed,
     *     queries_seen_near: int,
     *     queries_seen_market: int,
     *     queries_seen_anywhere: int,
     *     best_position: int,
     *     representative_position: int,
     *     rating: float,
     *     review_count: mixed,
     *     current: bool,
     *     importance: string
     * }>
     */
    public function competitorRecurrence(Tenant $tenant, array $locationIds): array
    {
        $rows = collect();
        foreach (Location::query()->where('tenant_id', $tenant->id)->whereIn('id', $locationIds)->where('status', 'active')->get() as $location) {
            $terms = LocationVisibilityTerm::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('is_active', true)->get();
            foreach ($terms as $term) {
                foreach (['near_premises', 'market_reference'] as $role) {
                    $snapshot = $this->evidence->latestObservedSnapshot($location, $term, $role);
                    if ($snapshot === null) {
                        continue;
                    }
                    $results = LocationVisibilityResult::query()
                        ->where('snapshot_id', $snapshot->id)
                        ->where('is_target', false)
                        ->get();
                    foreach ($results as $result) {
                        $rows->push([
                            'business_key' => $result->place_id ?: ($result->feature_id ?: mb_strtolower((string) $result->business_name)),
                            'business_name' => (string) $result->business_name,
                            'place_id' => $result->place_id,
                            'feature_id' => $result->feature_id,
                            'position' => (int) $result->position,
                            'role' => $role,
                            'rating_value' => $result->rating_value,
                            'votes_count' => $result->votes_count,
                        ]);
                    }
                }
            }
        }

        $grouped = $rows->groupBy('business_key');

        return $grouped
            ->map(
                /**
                 * @return array{
                 *     business_key: string,
                 *     name: string,
                 *     place_id: mixed,
                 *     queries_seen_near: int,
                 *     queries_seen_market: int,
                 *     queries_seen_anywhere: int,
                 *     best_position: int,
                 *     representative_position: int,
                 *     rating: float,
                 *     review_count: mixed,
                 *     current: bool,
                 *     importance: string
                 * }
                 */
                function (Collection $group): array {
                    $first = $group->first();
                    $near = $group->where('role', 'near_premises')->count();
                    $market = $group->where('role', 'market_reference')->count();
                    $anywhere = $group->count();
                    $best = (int) $group->pluck('position')->min();
                    $ratingValues = $group->pluck('rating_value')->filter(fn (mixed $v): bool => is_numeric($v))->values();

                    return [
                        'business_key' => (string) $first['business_key'],
                        'name' => (string) $first['business_name'],
                        'place_id' => $first['place_id'],
                        'queries_seen_near' => $near,
                        'queries_seen_market' => $market,
                        'queries_seen_anywhere' => $anywhere,
                        'best_position' => $best,
                        'representative_position' => $best,
                        'rating' => $ratingValues->isNotEmpty() ? round((float) $ratingValues->average(), 2) : null,
                        'review_count' => $group->pluck('votes_count')->filter(fn (mixed $v): bool => is_numeric($v))->max(),
                        'current' => $anywhere > 0,
                        'importance' => $this->importance([
                            'queries_seen_anywhere' => $anywhere,
                            'queries_seen_market' => $market,
                            'best_position' => $best,
                        ]),
                    ];
                }
            )
            ->values()
            ->sortByDesc('queries_seen_anywhere')
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function outcomeForOpportunity(Location $location, string $query, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $decision = $this->decisions->decisionFor($location);
        $term = LocationVisibilityTerm::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('term', $query)
            ->first();
        if ($term === null || (string) ($decision['priority_query'] ?? '') !== $query) {
            return ['available' => false, 'causality' => 'not_claimed'];
        }

        $candidate = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->where('metadata->source', 'local_visibility')
            ->latest('id')
            ->first();
        if ($candidate === null || $candidate->created_at === null) {
            return ['available' => false, 'causality' => 'not_claimed'];
        }

        $before = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->where('metadata->origin_role', 'market_reference')
            ->where('searched_at', '<', $candidate->created_at)
            ->latest('searched_at')
            ->first();
        $beforePosition = $before?->target_found ? $before?->target_position : null;
        $after = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->where('metadata->origin_role', 'market_reference')
            ->where('searched_at', '>=', $candidate->created_at)
            ->latest('searched_at')
            ->first();

        return [
            'available' => true,
            'action' => (string) $candidate->title,
            'action_created_at' => $candidate->created_at->toDateTimeString(),
            'action_published' => in_array($candidate->publish_status, ['published'], true),
            'position_before' => $beforePosition,
            'position_after' => $after?->target_position,
            'window' => $before !== null && $after !== null ? $before->searched_at->diffInDays($after->searched_at).' day(s)' : null,
            'causality' => 'not_claimed',
            'wording' => $beforePosition !== null && $after !== null
                ? sprintf('After the action, market-reference position moved from #%d to #%d.', $beforePosition, (int) $after->target_position)
                : 'Insufficient before/after observation.',
        ];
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
        $latestPost = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('publish_status', 'published')
            ->latest('updated_at')
            ->first();

        return [
            'rating' => $snapshot?->rating,
            'review_count' => $snapshot?->review_count,
            'last_verified_post_at' => $latestPost?->provider_confirmed_at?->toDateTimeString(),
            'source_basis' => 'google',
        ];
    }

    /**
     * @return array<int, array{
     *     business_key: mixed,
     *     name: string,
     *     place_id: mixed,
     *     positions: array<int, mixed>,
     *     best_position: int,
     *     rating: mixed,
     *     review_count: mixed,
     *     source: 'provider_result'
     * }>
     */
    private function competitorsForTerm(Location $location, LocationVisibilityTerm $term): array
    {
        $snapshots = collect();
        foreach (['near_premises', 'market_reference'] as $role) {
            $snapshot = $this->evidence->latestObservedSnapshot($location, $term, $role);
            if ($snapshot !== null) {
                $snapshots->push($snapshot);
            }
        }
        if ($snapshots->isEmpty()) {
            return [];
        }

        return LocationVisibilityResult::query()
            ->whereIn('snapshot_id', $snapshots->pluck('id')->all())
            ->where('is_target', false)
            ->get()
            ->groupBy(fn (LocationVisibilityResult $result): string => $result->place_id ?: ($result->feature_id ?: $result->name))
            ->map(
                /**
                 * @return array{
                 *     business_key: mixed,
                 *     name: string,
                 *     place_id: mixed,
                 *     positions: array<int, mixed>,
                 *     best_position: int,
                 *     rating: mixed,
                 *     review_count: mixed,
                 *     source: 'provider_result'
                 * }
                 */
                fn (Collection $group): array => [
                    'business_key' => $group->first()->place_id ?: ($group->first()->feature_id ?: (string) $group->first()->name),
                    'name' => (string) ($group->first()->name ?? ''),
                    'place_id' => $group->first()->place_id,
                    'positions' => $group->pluck('position')->sort()->values()->all(),
                    'best_position' => (int) $group->pluck('position')->min(),
                    'rating' => $group->first()->rating_value,
                    'review_count' => $group->first()->votes_count,
                    'source' => 'provider_result',
                ]
            )
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $ownFacts
     * @param  array<int, array<string, mixed>>  $competitors
     * @return array<string, mixed>
     */
    private function observableDifferences(array $ownFacts, array $competitors): array
    {
        $competitorRows = collect($competitors);
        if ($competitorRows->isEmpty()) {
            return ['rating' => 'not_comparable', 'review_volume' => 'not_comparable', 'content_freshness' => 'not_available', 'profile' => 'not_available'];
        }

        $topCompetitor = $competitorRows->sortBy('best_position')->first();
        $ratingDifference = null;
        if (is_numeric($ownFacts['rating']) && is_numeric($topCompetitor['rating'])) {
            $ratingDifference = round((float) $ownFacts['rating'] - (float) $topCompetitor['rating'], 2);
        }
        $reviewVolume = null;
        if (is_numeric($ownFacts['review_count']) && is_numeric($topCompetitor['review_count'])) {
            $own = (int) $ownFacts['review_count'];
            $comp = (int) $topCompetitor['review_count'];
            $reviewVolume = $comp >= $own * self::REVIEW_VOLUME_RATIO_MATERIAL ? 'competitor_materially_more'
                : ($own >= $comp * self::REVIEW_VOLUME_RATIO_MATERIAL ? 'own_materially_more' : 'comparable');
        }

        return [
            'rating_difference' => $ratingDifference,
            'rating_difference_state' => $ratingDifference === null ? 'not_available' : (abs($ratingDifference) >= self::RATING_DIFFERENCE_MATERIAL ? 'material' : 'minor'),
            'review_volume' => $reviewVolume,
            'review_volume_state' => $reviewVolume === null ? 'not_available' : $reviewVolume,
            'content_freshness' => 'not_available',
            'profile' => 'not_available',
            'source_basis' => 'google_only',
        ];
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $compare
     * @param  array<int, array<string, mixed>>  $competitors
     * @param  array<string, mixed>  $differences
     */
    private function gapTypeFor(array $decision, array $compare, string $marketTrend, array $competitors, array $differences, string $freshness, bool $isPriorityQuery): string
    {
        if ($freshness === 'stale') {
            return CompetitiveGapType::INSUFFICIENT_DATA;
        }

        if (! $compare['near_premises_found'] && ! $compare['market_reference_found']) {
            return CompetitiveGapType::INSUFFICIENT_DATA;
        }

        if ($isPriorityQuery) {
            $reason = (string) ($decision['priority_reason_code'] ?? '');
            if ($reason === LocalVisibilityManagerDecisionService::REASON_STRONG_NEAR_WEAK_MARKET) {
                return CompetitiveGapType::STRONG_NEAR_WEAK_MARKET;
            }
            if ($reason === LocalVisibilityManagerDecisionService::REASON_MARKET_DECLINING) {
                return CompetitiveGapType::MARKET_DECLINING;
            }
            if ($reason === LocalVisibilityManagerDecisionService::REASON_STRONG_BOTH) {
                return CompetitiveGapType::NO_OBVIOUS_CONTROLLABLE_GAP;
            }
        }

        $nearPosition = (int) ($compare['near_premises_position'] ?? 99);
        $marketPosition = (int) ($compare['market_reference_position'] ?? 99);
        $nearStrong = (bool) $compare['near_premises_found'] && $nearPosition <= 3;
        $marketStrong = (bool) $compare['market_reference_found'] && $marketPosition <= 3;

        // We already hold a top-3 market position for this query; the evidence
        // shows no controllable gap for this specific query.
        if ($marketStrong) {
            return CompetitiveGapType::NO_OBVIOUS_CONTROLLABLE_GAP;
        }

        $competitorRows = collect($competitors);
        $strongRecurrence = $competitorRows->filter(fn (array $c): bool => (int) $c['best_position'] <= 3)->count() >= 2;
        if ($strongRecurrence) {
            return CompetitiveGapType::COMPETITOR_DOMINANCE;
        }

        $topCompetitor = $competitorRows->sortBy('best_position')->first();
        $topInTop3 = $topCompetitor !== null && (int) $topCompetitor['best_position'] <= 3;
        if ($topInTop3 && ($differences['rating_difference_state'] ?? null) === 'material') {
            return CompetitiveGapType::REPUTATION_GAP;
        }
        if ($topInTop3 && ($differences['review_volume_state'] ?? null) === 'competitor_materially_more') {
            return CompetitiveGapType::REVIEW_VOLUME_GAP;
        }

        if ($nearStrong && ! $marketStrong) {
            return CompetitiveGapType::STRONG_NEAR_WEAK_MARKET;
        }

        return CompetitiveGapType::NO_OBVIOUS_CONTROLLABLE_GAP;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function importance(array $row): string
    {
        $anywhere = (int) ($row['queries_seen_anywhere'] ?? 0);
        $market = (int) ($row['queries_seen_market'] ?? 0);
        $best = (int) ($row['best_position'] ?? 99);
        if ($anywhere >= 3 && $best <= 3) {
            return CompetitorImportance::PRIMARY_COMPETITOR;
        }
        if ($market >= 2 || $anywhere >= 3) {
            return CompetitorImportance::RECURRING_COMPETITOR;
        }
        if ($anywhere === 1) {
            return CompetitorImportance::QUERY_SPECIFIC_COMPETITOR;
        }

        return CompetitorImportance::OCCASIONAL_COMPETITOR;
    }

    private function clusterFor(Location $location, LocationVisibilityTerm $term): string
    {
        $intent = (string) ($term->metadata['intent_class'] ?? '');
        $query = mb_strtolower((string) $term->term);
        $city = mb_strtolower((string) ($location->city ?? ''));
        $isLocationModified = $city !== '' && str_contains($query, $city);
        if ($intent === 'distinctive_name_overlap') {
            return CompetitiveQueryCluster::SPECIALTY;
        }
        if ($isLocationModified) {
            return CompetitiveQueryCluster::LOCATION_MODIFIED;
        }
        if (str_contains($query, 'near') || str_contains($query, 'best') || str_contains($query, 'top')) {
            return CompetitiveQueryCluster::HIGH_INTENT;
        }

        return CompetitiveQueryCluster::CORE_CATEGORY;
    }

    private function freshness(Location $location, LocationVisibilityTerm $term, Carbon $now): string
    {
        $snapshot = $this->evidence->latestObservedSnapshot($location, $term, 'market_reference')
            ?? $this->evidence->latestObservedSnapshot($location, $term, 'near_premises');

        return $snapshot === null || $snapshot->searched_at->lt($now->copy()->subDays(14)) ? 'stale' : 'fresh';
    }

    private function latestObservedAt(Location $location, LocationVisibilityTerm $term): ?string
    {
        $snapshot = $this->evidence->latestObservedSnapshot($location, $term, 'market_reference')
            ?? $this->evidence->latestObservedSnapshot($location, $term, 'near_premises');

        return $snapshot?->searched_at?->toDateTimeString();
    }

    /**
     * @param  array<string, mixed>  $differences
     */
    private function priorityBand(string $gapType, string $actionState, string $marketTrend, array $differences): string
    {
        if ($gapType === CompetitiveGapType::INSUFFICIENT_DATA || $gapType === CompetitiveGapType::NO_OBVIOUS_CONTROLLABLE_GAP) {
            return CompetitivePriorityBand::MONITOR;
        }
        if ($gapType === CompetitiveGapType::STRONG_NEAR_WEAK_MARKET && $actionState === LocalVisibilityActionBridgeService::STATE_NEEDS_HUMAN) {
            return CompetitivePriorityBand::SEVERE_DETERIORATION_ACTIONABLE;
        }
        if ($gapType === CompetitiveGapType::STRONG_NEAR_WEAK_MARKET) {
            return CompetitivePriorityBand::STRONG_NEAR_WEAK_MARKET;
        }
        if ($gapType === CompetitiveGapType::COMPETITOR_DOMINANCE && $actionState !== LocalVisibilityActionBridgeService::STATE_ALREADY_HANDLED) {
            return CompetitivePriorityBand::COMPETITOR_DOMINANCE_CONTROLLABLE;
        }
        if ($gapType === CompetitiveGapType::PROFILE_FOUNDATION_GAP) {
            return CompetitivePriorityBand::PROFILE_FOUNDATION;
        }
        if (in_array($gapType, [CompetitiveGapType::REPUTATION_GAP, CompetitiveGapType::REVIEW_VOLUME_GAP], true)) {
            return CompetitivePriorityBand::REPUTATION_REVIEW_GAP;
        }
        if ($gapType === CompetitiveGapType::CONTENT_FRESHNESS_GAP) {
            return CompetitivePriorityBand::CONTENT_OPPORTUNITY;
        }

        return CompetitivePriorityBand::MONITOR;
    }

    private function bandOrder(string $band): int
    {
        return match ($band) {
            CompetitivePriorityBand::SEVERE_DETERIORATION_ACTIONABLE => 1,
            CompetitivePriorityBand::STRONG_NEAR_WEAK_MARKET => 2,
            CompetitivePriorityBand::COMPETITOR_DOMINANCE_CONTROLLABLE => 3,
            CompetitivePriorityBand::PROFILE_FOUNDATION => 4,
            CompetitivePriorityBand::REPUTATION_REVIEW_GAP => 5,
            CompetitivePriorityBand::CONTENT_OPPORTUNITY => 6,
            default => 7,
        };
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function freshLocationCount(Tenant $tenant, array $locationIds): int
    {
        return LocationVisibilitySnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('searched_at', '>=', now()->subDays(14))
            ->distinct('location_id')
            ->count('location_id');
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<int, array<string, mixed>>
     */
    private function crossLocationPatterns(Tenant $tenant, array $locationIds): array
    {
        $recurrence = collect($this->competitorRecurrence($tenant, $locationIds));
        $byKey = $recurrence->groupBy('business_key');

        return $recurrence
            ->filter(fn (array $row): bool => (int) $row['queries_seen_anywhere'] >= 2)
            ->map(function (array $row) use ($byKey): array {
                $group = $byKey->get($row['business_key'], collect());

                return [
                    'business_key' => $row['business_key'],
                    'name' => $row['name'],
                    'queries_seen_anywhere' => $row['queries_seen_anywhere'],
                    'best_position' => $row['best_position'],
                    'importance' => $row['importance'],
                    'locations' => $group->count(),
                ];
            })
            ->values()
            ->all();
    }
}
