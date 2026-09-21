<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 31A — deterministic visibility metrics.
 *
 * Everything here is arithmetic over stored observations. No AI, no provider
 * call, no composite score, and no metric is emitted when the sample cannot
 * support it.
 */
class LocalVisibilityMetricsService
{
    public const DATA_FRESH = 'FRESH';

    public const DATA_STALE = 'STALE';

    public const DATA_INSUFFICIENT = 'INSUFFICIENT_DATA';

    public const DATA_NOT_MEASURED = 'NOT_MEASURED';

    public const VISIBILITY_STRONG = 'STRONG';

    public const VISIBILITY_MIXED = 'MIXED';

    public const VISIBILITY_NEEDS_ATTENTION = 'NEEDS_ATTENTION';

    public const VISIBILITY_NEEDS_REFRESH = 'NEEDS_REFRESH';

    public const VISIBILITY_NOT_ENOUGH_DATA = 'NOT_ENOUGH_DATA';

    public const TREND_IMPROVING = 'IMPROVING';

    public const TREND_STABLE = 'STABLE';

    public const TREND_DECLINING = 'DECLINING';

    public const TREND_UNKNOWN = 'NOT_ENOUGH_HISTORY';

    /** A search needs at least this many observations before an average is meaningful. */
    public const MIN_OBSERVATIONS_FOR_AVERAGE = 3;

    /** A location needs at least this many observations to be judged at all. */
    public const MIN_OBSERVATIONS_FOR_JUDGEMENT = 3;

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly LocalVisibilitySearchQuality $searchQuality,
    ) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function forTenant(Tenant $tenant, User $user): Collection
    {
        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant);

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('id')
            ->get()
            ->map(fn (Location $location): array => $this->forLocation($location));
    }

    /**
     * @return array<string, mixed>
     */
    public function forLocation(Location $location): array
    {
        $terms = LocationVisibilityTerm::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderBy('id')
            ->get();

        /*
         * Step 31B.1 — invalidated (wrong-market) measurements stay in the
         * database as audit history but never enter the canonical dataset.
         *
         * Step 31C.1 — the same is true for observations of searches that are
         * no longer eligible (malformed, retired, superseded, wrong market).
         * ONE canonical contract decides eligibility; no metric may compare a
         * valid search against a retired one.
         */
        $storedSnapshots = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('invalidated_at')
            ->orderBy('searched_at')
            ->get();

        $eligibleTermIds = $this->searchQuality->eligibleTermIds($location);
        $snapshots = $storedSnapshots
            ->whereIn('tracked_term_id', $eligibleTermIds)
            ->values();
        $eligibleTerms = $terms->whereIn('id', $eligibleTermIds)->values();

        $observations = $snapshots->where('status', 'success');
        $lastMeasuredAt = $snapshots->max('searched_at');
        $dataAgeDays = $lastMeasuredAt !== null
            ? (int) Carbon::parse((string) $lastMeasuredAt)->diffInDays(now())
            : null;
        $cadenceDays = max(1, (int) config('services.greplio.local_visibility.refresh_cadence_days', 7));

        /*
         * Freshness is deterministic: never measured, too few observations to
         * judge, old enough to refresh, or fresh.
         */
        $dataState = match (true) {
            $snapshots->isEmpty() => self::DATA_NOT_MEASURED,
            $observations->count() < self::MIN_OBSERVATIONS_FOR_JUDGEMENT => self::DATA_INSUFFICIENT,
            $dataAgeDays !== null && $dataAgeDays > $cadenceDays * 2 => self::DATA_STALE,
            default => self::DATA_FRESH,
        };

        $byOrigin = [
            'near_business' => $this->originSlice($observations, 'near_premises'),
            'broader_area' => $this->originSlice($observations, 'market_reference'),
        ];

        $perSearch = $this->perSearch($eligibleTerms, $observations);
        $ranked = collect($perSearch)
            ->filter(fn (array $row): bool => $row['average_position'] !== null)
            ->sortBy('average_position')
            ->values();

        /*
         * Step 31C.1 — comparing a valid search against a retired one is
         * never allowed. With fewer than two comparable searches there is no
         * strongest/weakest comparison to make, and the customer is told that
         * plainly instead of being shown a manufactured gap.
         */
        $comparable = $ranked->count() >= 2;
        $strongest = $comparable ? $ranked->first() : null;
        $weakest = $comparable ? $ranked->last() : null;

        $truth = app(LocalVisibilityLocationTruthService::class)->forLocation($location);

        return [
            'location_id' => (int) $location->id,
            'location' => (string) $location->name,
            'city' => (string) ($location->city ?? ''),
            'trusted_geography' => $truth['state'] === LocalVisibilityLocationTruthService::STATE_TRUSTED
                ? $truth['trusted_city']
                : null,
            'location_truth_state' => $truth['state'],
            'data_state' => $dataState,
            'last_measured_at' => $lastMeasuredAt !== null ? Carbon::parse((string) $lastMeasuredAt)->toIso8601String() : null,
            'data_age_days' => $dataAgeDays,
            'refresh_cadence_days' => $cadenceDays,
            'tracked_searches' => $terms->where('is_active', true)->count(),
            'eligible_searches' => $eligibleTerms->count(),
            'retired_observations' => $storedSnapshots->count() - $snapshots->count(),
            'comparison_available' => $comparable,
            'observations_count' => $observations->count(),
            'found_observations' => $observations->where('target_found', true)->count(),
            'top_3_observations' => $this->positionCount($observations, 3),
            'top_10_observations' => $this->positionCount($observations, 10),
            'near_business' => $byOrigin['near_business'],
            'broader_area' => $byOrigin['broader_area'],
            'searches' => $perSearch,
            'strongest_search' => $strongest,
            'weakest_search' => $weakest,
            'biggest_measured_gap' => $this->biggestGap($strongest, $weakest),
            'trend' => $this->trend($eligibleTerms, $observations),
            'competitors' => $this->competitors($location, $eligibleTerms, $observations),
            /*
             * Step 31C — canonical context signature inputs. A change to the
             * tracked-search set, to the invalidated measurements or to the
             * current dataset must invalidate any stored intelligence.
             */
            'search_set' => $eligibleTerms
                ->map(fn (LocationVisibilityTerm $term): array => [
                    'id' => (int) $term->id,
                    'term' => (string) $term->term,
                ])
                ->values()
                ->all(),
            'eligibility_signature' => $this->searchQuality->eligibilitySignature($location),
            'invalidated_observations' => LocationVisibilitySnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->whereNotNull('invalidated_at')
                ->count(),
            'measurement_failures' => $snapshots->where('status', '!=', 'success')->count(),
            'origins_used' => $observations
                ->map(fn (LocationVisibilitySnapshot $snapshot): string => $this->originRole($snapshot))
                ->unique()
                ->values()
                ->all(),
        ];
    }

    /**
     * The portfolio contract Step 31B will render: one row per location.
     *
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    public function portfolioRow(array $metrics): array
    {
        return [
            'location_id' => $metrics['location_id'],
            'location' => $metrics['location'],
            'visibility_state' => $this->visibilityState($metrics),
            'trend' => $this->trendLabel((string) ($metrics['trend']['state'] ?? '')),
            'biggest_opportunity' => $metrics['biggest_measured_gap']['plain_language'] ?? null,
            'last_checked' => $metrics['last_measured_at'],
            'data_state' => $metrics['data_state'],
        ];
    }

    /**
     * Deterministic classification, documented in the artifact:
     * - NOT_ENOUGH_DATA: fewer observations than the judgement floor, or none.
     * - NEEDS_REFRESH: enough data, but older than twice the refresh cadence.
     * - NEEDS_ATTENTION: found in fewer than half of the sampled searches, or
     *   no top-10 observation at all.
     * - STRONG: found in at least 70% of observations with at least one top-3.
     * - MIXED: everything else with enough data.
     *
     * @param  array<string, mixed>  $metrics
     */
    public function visibilityState(array $metrics): string
    {
        if ($metrics['observations_count'] < self::MIN_OBSERVATIONS_FOR_JUDGEMENT) {
            return self::VISIBILITY_NOT_ENOUGH_DATA;
        }

        if ($metrics['data_state'] === self::DATA_STALE) {
            return self::VISIBILITY_NEEDS_REFRESH;
        }

        $found = (int) $metrics['found_observations'];
        $total = max(1, (int) $metrics['observations_count']);
        $ratio = $found / $total;

        if ($ratio < 0.5 || (int) $metrics['top_10_observations'] === 0) {
            return self::VISIBILITY_NEEDS_ATTENTION;
        }

        if ($ratio >= 0.7 && (int) $metrics['top_3_observations'] > 0) {
            return self::VISIBILITY_STRONG;
        }

        return self::VISIBILITY_MIXED;
    }

    public function trendLabel(string $trend): string
    {
        return match ($trend) {
            self::TREND_IMPROVING => 'IMPROVING',
            self::TREND_DECLINING => 'DECLINING',
            self::TREND_STABLE => 'STABLE',
            default => 'NOT_ENOUGH_HISTORY',
        };
    }

    /**
     * @param  Collection<int, LocationVisibilitySnapshot>  $observations
     * @return array<string, mixed>
     */
    private function originSlice(Collection $observations, string $role): array
    {
        $slice = $observations->filter(fn (LocationVisibilitySnapshot $snapshot): bool => $this->originRole($snapshot) === $role);
        $found = $slice->where('target_found', true);
        $positions = $found->pluck('target_position')->filter(fn (mixed $value): bool => $value !== null)->map(fn (mixed $value): int => (int) $value);

        return [
            'found' => $found->count(),
            'total' => $slice->count(),
            'average_observed_position' => $positions->count() >= self::MIN_OBSERVATIONS_FOR_AVERAGE
                ? round((float) $positions->avg(), 1)
                : null,
        ];
    }

    private function originRole(LocationVisibilitySnapshot $snapshot): string
    {
        $label = (string) ($snapshot->search_origin_label ?? '');

        if (str_starts_with($label, 'market_reference') || $snapshot->search_origin_latitude === null) {
            return 'market_reference';
        }

        return 'near_premises';
    }

    private function positionCount(Collection $observations, int $limit): int
    {
        return $observations
            ->filter(fn (LocationVisibilitySnapshot $snapshot): bool => $snapshot->target_found === true
                && $snapshot->target_position !== null
                && (int) $snapshot->target_position <= $limit)
            ->count();
    }

    /**
     * @param  Collection<int, LocationVisibilityTerm>  $terms
     * @param  Collection<int, LocationVisibilitySnapshot>  $observations
     * @return array<int, array<string, mixed>>
     */
    private function perSearch(Collection $terms, Collection $observations): array
    {
        return $terms
            /* Canonical searches are the active ones: a retired search is not part of the dataset. */
            ->filter(fn (LocationVisibilityTerm $term): bool => (bool) $term->is_active)
            ->values()
            ->map(function (LocationVisibilityTerm $term) use ($observations): array {
                $rows = $observations->where('tracked_term_id', $term->id);
                $found = $rows->where('target_found', true);
                $positions = $found
                    ->pluck('target_position')
                    ->filter(fn (mixed $value): bool => $value !== null)
                    ->map(fn (mixed $value): int => (int) $value)
                    ->sort()
                    ->values();

                return [
                    'term' => (string) $term->term,
                    'active' => (bool) $term->is_active,
                    'observations' => $rows->count(),
                    'found' => $found->count(),
                    'best_observed_position' => $positions->first(),
                    'average_position' => $positions->count() >= self::MIN_OBSERVATIONS_FOR_AVERAGE
                        ? round((float) $positions->avg(), 1)
                        : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $strongest
     * @param  array<string, mixed>|null  $weakest
     * @return array<string, mixed>|null
     */
    private function biggestGap(?array $strongest, ?array $weakest): ?array
    {
        if ($strongest === null || $weakest === null || $strongest['term'] === $weakest['term']) {
            return null;
        }

        $gap = (float) $weakest['average_position'] - (float) $strongest['average_position'];

        if ($gap <= 0) {
            return null;
        }

        return [
            'strong_search' => (string) $strongest['term'],
            'strong_average_position' => $strongest['average_position'],
            'weak_search' => (string) $weakest['term'],
            'weak_average_position' => $weakest['average_position'],
            'average_position_gap' => round($gap, 1),
            'plain_language' => 'Visibility for "'.$weakest['term'].'" is weaker than for "'.$strongest['term'].'".',
        ];
    }

    /**
     * @param  Collection<int, LocationVisibilityTerm>  $terms
     * @param  Collection<int, LocationVisibilitySnapshot>  $observations
     * @return array<string, mixed>
     */
    private function trend(Collection $terms, Collection $observations): array
    {
        $movements = [];

        foreach ($terms as $term) {
            $rows = $observations
                ->where('tracked_term_id', $term->id)
                ->sortBy('searched_at')
                ->values();

            $withPosition = $rows->filter(fn (LocationVisibilitySnapshot $snapshot): bool => $snapshot->target_found === true
                && $snapshot->target_position !== null);

            if ($withPosition->count() < 2) {
                continue;
            }

            $first = (int) $withPosition->first()->target_position;
            $last = (int) $withPosition->last()->target_position;
            $movements[] = $last - $first;
        }

        if ($movements === []) {
            return ['state' => self::TREND_UNKNOWN, 'measured_searches_with_history' => 0, 'average_position_change' => null];
        }

        $average = round(array_sum($movements) / count($movements), 1);

        return [
            'state' => match (true) {
                $average <= -2.0 => self::TREND_IMPROVING,
                $average >= 2.0 => self::TREND_DECLINING,
                default => self::TREND_STABLE,
            },
            'measured_searches_with_history' => count($movements),
            /* Positive means the observed position number grew (weaker). */
            'average_position_change' => $average,
        ];
    }

    /**
     * Competitors that recur across the sampled searches, bounded to the
     * strongest three. Only observed placements are counted.
     *
     * @param  Collection<int, LocationVisibilityTerm>  $terms
     * @param  Collection<int, LocationVisibilitySnapshot>  $observations
     * @return array<int, array<string, mixed>>
     */
    private function competitors(Location $location, Collection $terms, Collection $observations): array
    {
        $snapshotIds = $observations->pluck('id');

        if ($snapshotIds->isEmpty()) {
            return [];
        }

        $results = LocationVisibilityResult::query()
            ->whereIn('snapshot_id', $snapshotIds)
            ->get();

        $ownName = mb_strtolower(trim((string) $location->name));

        return $results
            ->groupBy(fn (LocationVisibilityResult $result): string => mb_strtolower(trim((string) $result->business_name)))
            ->reject(fn (Collection $group, string $name): bool => $name === '' || $name === $ownName)
            ->map(function (Collection $group): array {
                /** @var LocationVisibilityResult $best */
                $best = $group->sortBy('position')->first();

                return [
                    'name' => (string) $best->business_name,
                    'occurrences' => $group->count(),
                    'best_observed_position' => (int) $best->position,
                    'rating' => $best->rating_value !== null ? (float) $best->rating_value : null,
                    'review_count' => $best->votes_count !== null ? (int) $best->votes_count : null,
                ];
            })
            ->sortByDesc('occurrences')
            ->take(3)
            ->values()
            ->all();
    }
}
