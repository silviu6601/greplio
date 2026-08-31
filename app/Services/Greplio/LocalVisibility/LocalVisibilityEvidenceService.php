<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Dto\LocalVisibilityOrigin;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use Illuminate\Support\Collection;

/**
 * Deterministic comparison helpers for calibrated visibility evidence
 * (Step 4A.1).
 *
 * Positions are only compared like-for-like: same term, same origin role,
 * same origin method. Delta = market_reference_position -
 * near_premises_position (null when either origin did not find the target).
 * Competitor candidates follow an explicit deterministic rule — no AI
 * judgment, no fabricated significance.
 */
class LocalVisibilityEvidenceService
{
    public const CANDIDATE_MAX_BEST_POSITION = 20;

    public const TREND_UP = 'up';

    public const TREND_DOWN = 'down';

    public const TREND_UNCHANGED = 'unchanged';

    public const TREND_INSUFFICIENT_HISTORY = 'insufficient_history';

    public const STATE_STRONG_BOTH = 'strong_both';

    public const STATE_STRONG_NEAR_WEAKER_MARKET = 'strong_near_weaker_market';

    public const STATE_MARKET_STRONGER = 'market_stronger';

    public const STATE_MODERATE_BOTH = 'moderate_both';

    public const STATE_NOT_FOUND_NEAR = 'not_found_near';

    public const STATE_NOT_FOUND_MARKET = 'not_found_market';

    public const STATE_NOT_FOUND_BOTH = 'not_found_both';

    public const STATE_MEASUREMENT_FAILED = 'measurement_failed';

    public const STATE_INSUFFICIENT_DATA = 'insufficient_data';

    /** Near-premises positions at or above this are considered strong. */
    public const NEAR_STRONG_THRESHOLD = 3;

    /** Market-reference positions at or above this are considered strong. */
    public const MARKET_STRONG_THRESHOLD = 10;

    /**
     * Latest target position for a term at one origin role, or null when the
     * target was not found (null position, never a fabricated rank).
     */
    public function positionFor(Location $location, LocationVisibilityTerm $term, string $originRole): ?int
    {
        $snapshot = $this->latestObservedSnapshot($location, $term, $originRole);

        return $snapshot?->target_found ? (int) $snapshot->target_position : null;
    }

    public function latestSnapshot(Location $location, LocationVisibilityTerm $term, string $originRole): ?LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->where(function ($query) use ($originRole): void {
                $query->where('metadata->origin_role', $originRole);
                // Step 4A-era snapshots carry no origin metadata; they are
                // near-premises evidence by documented default.
                if ($originRole === LocalVisibilityOrigin::ROLE_NEAR_PREMISES) {
                    $query->orWhereNull('metadata->origin_role');
                }
            })
            ->latest('searched_at')
            ->first();
    }

    /**
     * Latest snapshot that represents a real measurement for the origin
     * (success or an empty-but-valid result window). Provider failures are
     * never treated as not-found observations.
     */
    public function latestObservedSnapshot(Location $location, LocationVisibilityTerm $term, string $originRole): ?LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->whereIn('status', [
                LocationVisibilitySnapshot::STATUS_SUCCESS,
                LocationVisibilitySnapshot::STATUS_EMPTY,
            ])
            ->where(function ($query) use ($originRole): void {
                $query->where('metadata->origin_role', $originRole);
                if ($originRole === LocalVisibilityOrigin::ROLE_NEAR_PREMISES) {
                    $query->orWhereNull('metadata->origin_role');
                }
            })
            ->latest('searched_at')
            ->first();
    }

    /**
     * @return array{
     *     term: string,
     *     intent_class: ?string,
     *     near_premises_found: bool,
     *     near_premises_position: ?int,
     *     market_reference_found: bool,
     *     market_reference_position: ?int,
     *     position_delta: ?int
     * }
     */
    public function compare(Location $location, LocationVisibilityTerm $term): array
    {
        $near = $this->positionFor($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $market = $this->positionFor($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE);

        return [
            'term' => (string) $term->term,
            'intent_class' => is_array($term->metadata) ? ($term->metadata['intent_class'] ?? null) : null,
            'near_premises_found' => $near !== null,
            'near_premises_position' => $near,
            'market_reference_found' => $market !== null,
            'market_reference_position' => $market,
            'position_delta' => $near !== null && $market !== null ? $market - $near : null,
        ];
    }

    /**
     * Dual-origin position gap for one tracked term.
     *
     * gap_state is deterministic and truthful: a numeric gap exists ONLY
     * when both origins measured the target; a missing measurement or a
     * provider failure is never turned into a fabricated numeric gap.
     *
     * @return array<string, mixed>
     */
    public function positionGap(Location $location, LocationVisibilityTerm $term): array
    {
        $near = $this->positionFor($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $market = $this->positionFor($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE);
        $nearSnapshot = $this->latestSnapshot($location, $term, LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
        $marketSnapshot = $this->latestSnapshot($location, $term, LocalVisibilityOrigin::ROLE_MARKET_REFERENCE);

        return [
            'near_found' => $near !== null,
            'near_position' => $near,
            'market_found' => $market !== null,
            'market_position' => $market,
            'position_gap' => $near !== null && $market !== null ? $market - $near : null,
            'state' => $this->stateFor($near, $market, $nearSnapshot, $marketSnapshot),
        ];
    }

    /**
     * Origin-specific trend for a term: compares the two latest observed
     * snapshots for the SAME origin role and origin method only. A
     * near-premises position is never compared against a market-reference
     * position as a trend.
     */
    public function trendFor(
        Location $location,
        LocationVisibilityTerm $term,
        string $originRole,
        string $originType,
    ): string {
        $latest = $this->latestSnapshot($location, $term, $originRole);

        if ($latest === null || ! $latest->target_found) {
            return self::TREND_INSUFFICIENT_HISTORY;
        }

        $previous = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('tracked_term_id', $term->id)
            ->where(function ($query) use ($originRole, $originType): void {
                $query->where(function ($origin) use ($originRole, $originType): void {
                    $origin->where('metadata->origin_role', $originRole)
                        ->where('metadata->origin_type', $originType);
                });

                if ($originRole === LocalVisibilityOrigin::ROLE_NEAR_PREMISES) {
                    $query->orWhere(function ($legacy): void {
                        $legacy->whereNull('metadata->origin_role')
                            ->whereNull('metadata->origin_type');
                    });
                }
            })
            ->where('searched_at', '<', $latest->searched_at)
            ->latest('searched_at')
            ->first();

        if ($previous === null || ! $previous->target_found) {
            return self::TREND_INSUFFICIENT_HISTORY;
        }

        $latestPosition = (int) $latest->target_position;
        $previousPosition = (int) $previous->target_position;

        if ($latestPosition < $previousPosition) {
            return self::TREND_UP;
        }

        if ($latestPosition > $previousPosition) {
            return self::TREND_DOWN;
        }

        return self::TREND_UNCHANGED;
    }

    /**
     * Deterministic dual-origin visibility state for one term.
     *
     * Simple explicit thresholds only (near <= 3, market <= 10). These are
     * Greplio's internal descriptive states, never Google-defined
     * categories and never an AI judgment.
     */
    private function stateFor(
        ?int $near,
        ?int $market,
        ?LocationVisibilitySnapshot $nearSnapshot,
        ?LocationVisibilitySnapshot $marketSnapshot,
    ): string {
        if ($nearSnapshot === null && $marketSnapshot === null) {
            return self::STATE_INSUFFICIENT_DATA;
        }

        if ($this->isFailedMeasurement($nearSnapshot) || $this->isFailedMeasurement($marketSnapshot)) {
            return self::STATE_MEASUREMENT_FAILED;
        }

        if ($near !== null && $market !== null) {
            if ($market < $near) {
                return self::STATE_MARKET_STRONGER;
            }

            if ($near <= self::NEAR_STRONG_THRESHOLD && $market <= self::MARKET_STRONG_THRESHOLD) {
                return self::STATE_STRONG_BOTH;
            }

            if ($near <= self::NEAR_STRONG_THRESHOLD && $market > self::MARKET_STRONG_THRESHOLD) {
                return self::STATE_STRONG_NEAR_WEAKER_MARKET;
            }

            return self::STATE_MODERATE_BOTH;
        }

        if ($near !== null && $market === null && $marketSnapshot !== null) {
            return self::STATE_NOT_FOUND_MARKET;
        }

        if ($market !== null && $near === null && $nearSnapshot !== null) {
            return self::STATE_NOT_FOUND_NEAR;
        }

        if ($near === null && $market === null && $nearSnapshot !== null && $marketSnapshot !== null) {
            return self::STATE_NOT_FOUND_BOTH;
        }

        return self::STATE_INSUFFICIENT_DATA;
    }

    private function isFailedMeasurement(?LocationVisibilitySnapshot $snapshot): bool
    {
        return $snapshot !== null
            && ! in_array($snapshot->status, [
                LocationVisibilitySnapshot::STATUS_SUCCESS,
                LocationVisibilitySnapshot::STATUS_EMPTY,
            ], true);
    }

    /**
     * Deterministic competitor-candidate rule over (term x origin) snapshots.
     *
     * Step 4A.2 — the candidate set is CURRENT-first: only the latest
     * observed snapshot per (term, origin role) drives recurrence, so
     * ancient historical appearances never dominate the current competitor
     * list. Historical observations are still counted and exposed
     * separately. A result business is a candidate when it appears in at
     * least two current (term, origin) pairs with a best position within
     * the candidate window, OR appears in both origin roles within the top
     * 10, OR sits adjacent to the target in a current snapshot.
     *
     * @param  Collection<int, LocationVisibilityTerm>  $terms
     * @param  array<int, string>  $originRoles
     * @return Collection<int, array<string, mixed>>
     */
    public function competitorCandidates(Location $location, Collection $terms, array $originRoles = []): Collection
    {
        $originRoles = $originRoles !== [] ? $originRoles : [
            LocalVisibilityOrigin::ROLE_NEAR_PREMISES,
            LocalVisibilityOrigin::ROLE_MARKET_REFERENCE,
        ];
        $currentSnapshots = collect();
        foreach ($terms as $term) {
            foreach ($originRoles as $role) {
                $snapshot = $this->latestObservedSnapshot($location, $term, $role);
                if ($snapshot !== null) {
                    $currentSnapshots->push($snapshot);
                }
            }
        }

        if ($currentSnapshots->isEmpty()) {
            return collect();
        }

        $historicalSnapshots = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('tracked_term_id', $terms->pluck('id')->all())
            ->where(function ($query) use ($originRoles): void {
                $query->whereIn('metadata->origin_role', $originRoles);
                if (in_array(LocalVisibilityOrigin::ROLE_NEAR_PREMISES, $originRoles, true)) {
                    $query->orWhereNull('metadata->origin_role');
                }
            })
            ->get();

        $currentResults = LocationVisibilityResult::query()
            ->whereIn('snapshot_id', $currentSnapshots->pluck('id')->all())
            ->where('is_target', false)
            ->get()
            ->groupBy(fn (LocationVisibilityResult $result): string => $this->businessKey($result));

        $historicalCounts = LocationVisibilityResult::query()
            ->whereIn('snapshot_id', $historicalSnapshots->pluck('id')->all())
            ->where('is_target', false)
            ->get()
            ->groupBy(fn (LocationVisibilityResult $result): string => $this->businessKey($result))
            ->map->count();

        $rows = $currentResults
            ->map(function (Collection $group) use ($currentSnapshots, $historicalCounts): ?array {
                /** @var Collection<int, LocationVisibilityResult> $group */
                $first = $group->first();
                $currentSnapshotIds = $group->pluck('snapshot_id')->unique()->values();
                $involved = $currentSnapshots->whereIn('id', $currentSnapshotIds->all());
                $pairs = $involved
                    ->map(fn (LocationVisibilitySnapshot $snapshot): string => (string) $snapshot->tracked_term_id.':'.$this->snapshotOriginRole($snapshot))
                    ->unique()
                    ->values();
                $nearTerms = $involved
                    ->filter(fn (LocationVisibilitySnapshot $snapshot): bool => $this->snapshotOriginRole($snapshot) === LocalVisibilityOrigin::ROLE_NEAR_PREMISES)
                    ->pluck('tracked_term_id')
                    ->unique()
                    ->count();
                $marketTerms = $involved
                    ->filter(fn (LocationVisibilitySnapshot $snapshot): bool => $this->snapshotOriginRole($snapshot) === LocalVisibilityOrigin::ROLE_MARKET_REFERENCE)
                    ->pluck('tracked_term_id')
                    ->unique()
                    ->count();
                $positions = $group->pluck('position')->map(fn (mixed $p): int => (int) $p)->sort()->values();
                $best = (int) $positions->first();
                $worst = (int) $positions->last();
                $nearPositions = $group
                    ->filter(function (LocationVisibilityResult $result) use ($involved): bool {
                        $snapshot = $involved->firstWhere('id', $result->snapshot_id);

                        return $snapshot !== null
                            && $this->snapshotOriginRole($snapshot) === LocalVisibilityOrigin::ROLE_NEAR_PREMISES;
                    })
                    ->pluck('position')
                    ->map(fn (mixed $p): int => (int) $p)
                    ->sort()
                    ->values();
                $marketPositions = $group
                    ->filter(function (LocationVisibilityResult $result) use ($involved): bool {
                        $snapshot = $involved->firstWhere('id', $result->snapshot_id);

                        return $snapshot !== null
                            && $this->snapshotOriginRole($snapshot) === LocalVisibilityOrigin::ROLE_MARKET_REFERENCE;
                    })
                    ->pluck('position')
                    ->map(fn (mixed $p): int => (int) $p)
                    ->sort()
                    ->values();
                $targetPositionBySnapshot = $currentSnapshots
                    ->mapWithKeys(fn (LocationVisibilitySnapshot $snapshot): array => [
                        (int) $snapshot->id => (int) $snapshot->target_position,
                    ])
                    ->filter();
                $adjacent = $group->contains(function (LocationVisibilityResult $result) use ($targetPositionBySnapshot): bool {
                    $target = $targetPositionBySnapshot[(int) $result->snapshot_id] ?? null;

                    return $target !== null && abs((int) $result->position - $target) <= 1;
                });
                $pairCount = $pairs->count();
                $originCount = $involved
                    ->map(fn (LocationVisibilitySnapshot $snapshot): string => $this->snapshotOriginRole($snapshot))
                    ->unique()
                    ->count();

                $candidate = ($pairCount >= 2 && $best <= self::CANDIDATE_MAX_BEST_POSITION)
                    || ($originCount >= 2 && $best <= 10)
                    || $adjacent;

                if (! $candidate) {
                    return null;
                }

                return [
                    'business_name' => (string) $first->business_name,
                    'place_id' => $first->place_id,
                    'feature_id' => $first->feature_id,
                    // Current recurrence metrics (never "N of 4 searches"
                    // ambiguity — these are term x origin pairs and current
                    // term presence per origin, both bounded by the active
                    // tracked set).
                    'active_query_origin_pairs_seen' => $pairCount,
                    'current_terms_seen_near' => $nearTerms,
                    'current_terms_seen_market' => $marketTerms,
                    'current_terms_seen_anywhere' => $involved->pluck('tracked_term_id')->unique()->count(),
                    'origin_cooccurrence_count' => $originCount,
                    'historical_observations' => (int) ($historicalCounts[$this->businessKey($first)] ?? 0),
                    'best_position' => $best,
                    'worst_position' => $worst,
                    'near_best_position' => $nearPositions->first(),
                    'market_best_position' => $marketPositions->first(),
                    'rating_value' => $first->rating_value,
                    'votes_count' => $first->votes_count,
                    'evidence_strength' => $this->evidenceStrength($pairCount, $originCount, $best, $adjacent),
                ];
            })
            ->filter()
            ->values()
            ->sortByDesc(fn (array $row): int => $row['current_terms_seen_anywhere'] * 100 + $row['active_query_origin_pairs_seen'] * 10 + $row['origin_cooccurrence_count'] * 2 + (21 - $row['best_position']))
            ->take(5)
            ->values();

        /** @var Collection<int, array<string, mixed>> $rows */
        return $rows;
    }

    private function evidenceStrength(int $pairCount, int $originCount, int $best, bool $adjacent): string
    {
        if ($originCount >= 2 && $pairCount >= 3 && $best <= 10) {
            return 'strong';
        }

        if ($pairCount >= 2 || $best <= 10 || $adjacent) {
            return 'moderate';
        }

        return 'weak';
    }

    private function snapshotOriginRole(LocationVisibilitySnapshot $snapshot): string
    {
        return (string) ($snapshot->metadata['origin_role'] ?? LocalVisibilityOrigin::ROLE_NEAR_PREMISES);
    }

    private function businessKey(LocationVisibilityResult $result): string
    {
        if (filled($result->place_id)) {
            return 'place:'.strtolower((string) $result->place_id);
        }

        if (filled($result->feature_id)) {
            return 'feature:'.strtolower((string) $result->feature_id);
        }

        return 'name:'.strtolower((string) $result->business_name);
    }
}
