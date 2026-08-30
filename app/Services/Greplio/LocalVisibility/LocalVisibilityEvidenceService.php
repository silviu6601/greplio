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

    /**
     * Latest target position for a term at one origin role, or null when the
     * target was not found (null position, never a fabricated rank).
     */
    public function positionFor(Location $location, LocationVisibilityTerm $term, string $originRole): ?int
    {
        $snapshot = $this->latestSnapshot($location, $term, $originRole);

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
     * Deterministic competitor-candidate rule over (term x origin) snapshots.
     *
     * A result business is a candidate when it appears in at least two
     * (term, origin) pairs with a best position within the candidate window,
     * OR appears in both origin roles within the top 10, OR sits adjacent to
     * the target in any snapshot.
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
        $snapshots = LocationVisibilitySnapshot::query()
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

        if ($snapshots->isEmpty()) {
            return collect();
        }

        $rows = LocationVisibilityResult::query()
            ->whereIn('snapshot_id', $snapshots->pluck('id')->all())
            ->where('is_target', false)
            ->get()
            ->groupBy(fn (LocationVisibilityResult $result): string => $this->businessKey($result))
            ->map(function (Collection $group) use ($snapshots): ?array {
                /** @var Collection<int, LocationVisibilityResult> $group */
                $first = $group->first();
                $snapshotIds = $group->pluck('snapshot_id')->unique()->values();
                $pairKeys = $snapshots
                    ->whereIn('id', $snapshotIds->all())
                    ->map(fn (LocationVisibilitySnapshot $snapshot): string => (string) $snapshot->tracked_term_id.':'.($snapshot->metadata['origin_role'] ?? LocalVisibilityOrigin::ROLE_NEAR_PREMISES))
                    ->unique()
                    ->values();
                $originRolesSeen = $snapshots
                    ->whereIn('id', $snapshotIds->all())
                    ->map(fn (LocationVisibilitySnapshot $snapshot): string => (string) ($snapshot->metadata['origin_role'] ?? LocalVisibilityOrigin::ROLE_NEAR_PREMISES))
                    ->unique()
                    ->values();
                $positions = $group->pluck('position')->map(fn (mixed $p): int => (int) $p)->sort()->values();
                $best = (int) $positions->first();
                $worst = (int) $positions->last();
                $targetPositionBySnapshot = $snapshots
                    ->whereIn('id', $snapshotIds->all())
                    ->mapWithKeys(fn (LocationVisibilitySnapshot $snapshot): array => [
                        (int) $snapshot->id => (int) $snapshot->target_position,
                    ])
                    ->filter();
                $adjacent = $group->contains(function (LocationVisibilityResult $result) use ($targetPositionBySnapshot): bool {
                    $target = $targetPositionBySnapshot[(int) $result->snapshot_id] ?? null;

                    return $target !== null && abs((int) $result->position - $target) <= 1;
                });
                $pairCount = $pairKeys->count();
                $originCount = $originRolesSeen->count();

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
                    'term_cooccurrence_count' => $pairCount,
                    'origin_cooccurrence_count' => $originCount,
                    'best_position' => $best,
                    'worst_position' => $worst,
                    'rating_value' => $first->rating_value,
                    'votes_count' => $first->votes_count,
                    'evidence_strength' => $this->evidenceStrength($pairCount, $originCount, $best, $adjacent),
                ];
            })
            ->filter()
            ->values()
            ->sortByDesc(fn (array $row): int => $row['term_cooccurrence_count'] * 10 + $row['origin_cooccurrence_count'] * 2 + (21 - $row['best_position']))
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
