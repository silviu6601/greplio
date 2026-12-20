<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Deterministic local visibility measurement.
 *
 * Local Visibility is the percentage of valid sampled Google Maps
 * observations where the business appeared in positions 1-3. Provider
 * failures are excluded from the denominator, but successful not-found
 * observations count as a valid observation below the top three.
 */
class LocalVisibilityService
{
    /**
     * Only completed, unambiguous observations count toward visibility.
     * Failures, timeouts, ambiguous identities and unexecuted observations are
     * excluded from the denominator so completeness is reported separately.
     */
    private const VALID_OBSERVATION_STATES = [
        'observed',
        'not_observed_within_sampled_depth',
    ];

    private const SERVICE_AREA_PATTERN = '/\b(plumb(?:er|ing)?|hvac|heating|cooling|air conditioning|electric|roof|contractor|repair|cleaning|landscap\w*|pest\s?control|locksmith|moving|painter|towing|delivery|mobile|appliance|garage door|handyman|lawn care|tree service|septic|drain cleaning|snow removal|fencing|paving|concrete|water damage|restoration|service area|travels to)\b/iu';

    private const LODGING_PATTERN = '/\b(hotel|inn|hostel|motel|resort|lodging|guest house)\b/iu';

    /**
     * @param  array<string, mixed>  $searchVisibility
     * @return array<string, mixed>
     */
    public function compute(array $searchVisibility): array
    {
        $geographicScans = (array) data_get($searchVisibility, 'geographic', []);
        $heatmapPoints = $geographicScans !== []
            ? collect($geographicScans)
                ->flatMap(fn (array $scan): array => (array) ($scan['points'] ?? []))
                ->values()
                ->all()
            : (array) data_get($searchVisibility, 'heatmap.points', []);
        $queries = $heatmapPoints !== []
            ? collect($heatmapPoints)
                ->map(fn (array $point): array => [
                    'query' => (string) ($point['query'] ?? $searchVisibility['heatmap']['keyword'] ?? ''),
                    'position' => is_numeric($point['position'] ?? null) ? (int) $point['position'] : null,
                    'status' => (string) ($point['state'] ?? $point['status'] ?? 'unknown'),
                ])
                ->values()
                ->all()
            : (array) ($searchVisibility['queries'] ?? []);

        return $this->computeQueries($queries, (int) ($searchVisibility['search_depth'] ?? 20));
    }

    /**
     * Bounded, dated and config-aware selection of which scans are the
     * authoritative current measurements. Repeated measurements of the same
     * keyword are never added together: the latest scan of the newest grid
     * configuration is the current value, the immediately previous comparable
     * scan is kept as the baseline, and every other scan is retained history.
     *
     * @param  array<string, mixed>  $searchVisibility
     * @return array{current: array<int, array<string, mixed>>, prior: array<int, array<string, mixed>>, historical: array<int, array<string, mixed>>}
     */
    public function authoritativeScans(array $searchVisibility): array
    {
        $scans = array_values((array) data_get($searchVisibility, 'geographic', []));

        if ($scans === []) {
            return ['current' => [], 'prior' => [], 'historical' => []];
        }

        $gridOf = fn (array $scan): int => $this->gridSize($scan);
        $grouped = [];

        foreach ($scans as $index => $scan) {
            $keyword = mb_strtolower(trim((string) ($scan['keyword'] ?? '')), 'UTF-8');
            $grouped[$keyword][] = $index;
        }

        $current = [];
        $prior = [];
        $used = [];

        foreach ($grouped as $indices) {
            usort($indices, function (int $left, int $right) use ($scans, $gridOf): int {
                $grid = $gridOf($scans[$right]) <=> $gridOf($scans[$left]);

                return $grid !== 0
                    ? $grid
                    : strcmp((string) ($scans[$right]['observed_at'] ?? ''), (string) ($scans[$left]['observed_at'] ?? ''));
            });
            $topGrid = $gridOf($scans[$indices[0]]);
            $candidates = array_values(array_filter($indices, fn (int $index): bool => $gridOf($scans[$index]) === $topGrid));
            $current[] = $scans[$candidates[0]];
            $used[$candidates[0]] = true;

            if (isset($candidates[1])) {
                $prior[] = $scans[$candidates[1]];
                $used[$candidates[1]] = true;
            }
        }

        $historical = [];

        foreach ($scans as $index => $scan) {
            if (isset($used[$index])) {
                continue;
            }

            $historical[] = $scan;
        }

        usort($historical, fn (array $left, array $right): int => strcmp(
            (string) ($right['observed_at'] ?? ''),
            (string) ($left['observed_at'] ?? ''),
        ));

        return [
            'current' => $current,
            'prior' => $prior,
            'historical' => $historical,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $queries
     * @return array<string, mixed>
     */
    private function computeQueries(array $queries, int $searchDepth = 20): array
    {
        $valid = [];
        $providerFailures = 0;

        foreach ($queries as $query) {
            if (! is_array($query)) {
                continue;
            }

            $state = (string) ($query['state'] ?? $query['status'] ?? 'unknown');

            if (! in_array($state, self::VALID_OBSERVATION_STATES, true)) {
                $providerFailures++;

                continue;
            }

            $position = is_numeric($query['position'] ?? null) ? (int) $query['position'] : null;
            $valid[] = [
                'query' => (string) ($query['query'] ?? ''),
                'position' => $position,
                'status' => $state,
            ];
        }

        $topThree = collect($valid)->filter(fn (array $row): bool => is_int($row['position']) && $row['position'] >= 1 && $row['position'] <= 3)->count();
        $topTen = collect($valid)->filter(fn (array $row): bool => is_int($row['position']) && $row['position'] >= 1 && $row['position'] <= 10)->count();
        $observedPositions = collect($valid)
            ->pluck('position')
            ->filter(fn ($position): bool => is_int($position))
            ->values();
        $foundPositions = $observedPositions->all();
        $notFound = collect($valid)->filter(fn (array $row): bool => $row['position'] === null)->count();
        $averageRank = $foundPositions === [] ? null : round($observedPositions->avg(), 2);
        $searchDepth = max(1, $searchDepth);
        $penalizedTotal = $foundPositions === []
            ? ($notFound > 0 ? $searchDepth + 1 : null)
            : round(
                ($observedPositions->sum() + ($notFound * ($searchDepth + 1)))
                / max(1, count($valid)),
                2,
            );
        $visibilityPercent = count($valid) === 0
            ? null
            : $this->percent($topThree, count($valid));

        return [
            'metric' => 'local_visibility',
            'score' => $visibilityPercent,
            'sufficient_evidence' => count($valid) >= 1,
            'valid_observations' => count($valid),
            'provider_failures' => $providerFailures,
            'top_three_observations' => $topThree,
            'top_ten_observations' => $topTen,
            'position_one' => collect($valid)->filter(fn (array $row): bool => $row['position'] === 1)->count(),
            'position_two' => collect($valid)->filter(fn (array $row): bool => $row['position'] === 2)->count(),
            'position_three' => collect($valid)->filter(fn (array $row): bool => $row['position'] === 3)->count(),
            'lower_observed_positions' => collect($valid)->filter(fn (array $row): bool => is_int($row['position']) && $row['position'] > 3)->count(),
            'not_found_within_sampled_depth' => $notFound,
            'found_observations' => count($foundPositions),
            'best_position' => $foundPositions === [] ? null : min($foundPositions),
            'average_observed_rank' => $averageRank,
            'average_total_rank_penalized' => $penalizedTotal,
            'search_depth' => $searchDepth,
            'disclaimer' => 'This is a sampled Google Maps visibility measurement, not the percentage of all customers who see the business.',
        ];
    }

    /**
     * The evidence derived wording may describe. Once a coordinate scan exists,
     * earlier single-point sightings and historical scans are context only, so
     * they are removed before anything is summarised or prioritised.
     *
     * @param  array<string, mixed>  $searchVisibility
     * @return array<string, mixed>
     */
    public function currentMeasurement(array $searchVisibility): array
    {
        $scans = (array) ($searchVisibility['geographic'] ?? []);

        if ($scans === []) {
            return array_diff_key($searchVisibility, ['historical_geographic' => true]);
        }

        return [
            'scope' => 'Google Maps coordinate scan; sampled observations, not a universal ranking.',
            'queries' => [],
            'measured' => array_map(function (array $scan): array {
                $valid = collect((array) ($scan['points'] ?? []))->where('status', '!=', 'provider_failure');
                $positions = $valid->pluck('position')->filter(fn (mixed $position): bool => is_numeric($position));

                return [
                    'query' => (string) ($scan['keyword'] ?? ''),
                    'observed_at' => $scan['observed_at'] ?? null,
                    'sampled_points' => $valid->count(),
                    'found' => $positions->count(),
                    'top_three' => $positions->filter(fn (mixed $position): bool => (int) $position <= 3)->count(),
                    'top_ten' => $positions->filter(fn (mixed $position): bool => (int) $position <= 10)->count(),
                    'best_position' => $positions->isEmpty() ? null : (int) $positions->min(),
                ];
            }, array_values($scans)),
        ];
    }

    public function computeForReport(ProspectReport $report): array
    {
        $headlineScans = $this->headlineScans($report);

        if ($headlineScans === []) {
            return $this->compute((array) $report->search_visibility);
        }

        return $this->computeForScans($headlineScans);
    }

    /**
     * The authoritative current scans used for the headline and every
     * same-scope comparison. Repeated measurements of one keyword are never
     * summed, and lighter historical grids are never mixed into a denser
     * current measurement: only the newest grid configuration is current, and
     * every retained scan of a different scope stays in history.
     *
     * @return array<int, array<string, mixed>>
     */
    public function headlineScans(ProspectReport $report): array
    {
        $authoritative = $this->authoritativeScans((array) $report->search_visibility);
        $current = $authoritative['current'];

        if ($current === []) {
            return [];
        }

        $maxGrid = max(array_map(fn (array $scan): int => $this->gridSize($scan), $current));

        return array_values(array_filter($current, fn (array $scan): bool => $this->gridSize($scan) === $maxGrid));
    }

    /**
     * @param  array<int, array<string, mixed>>  $scans
     * @return array<string, mixed>
     */
    public function computeForScans(array $scans): array
    {
        $queries = collect($scans)
            ->flatMap(fn (array $scan): array => (array) ($scan['points'] ?? []))
            ->map(fn (array $point): array => [
                'query' => (string) ($point['query'] ?? ''),
                'position' => is_numeric($point['position'] ?? null) ? (int) $point['position'] : null,
                'status' => (string) ($point['state'] ?? $point['status'] ?? 'unknown'),
            ])
            ->values()
            ->all();

        return $this->computeQueries($queries, (int) data_get($scans[0]['configuration'] ?? [], 'depth', 20));
    }

    /**
     * @param  array<string, mixed>  $scan
     */
    public function gridSize(array $scan): int
    {
        $configuration = (array) ($scan['configuration'] ?? $scan['request'] ?? []);
        $rows = data_get($configuration, 'grid_rows', $scan['grid_rows'] ?? null);
        $columns = data_get($configuration, 'grid_columns', $scan['grid_columns'] ?? null);

        if (is_numeric($rows) && is_numeric($columns) && (int) $rows > 0 && (int) $columns > 0) {
            return (int) $rows * (int) $columns;
        }

        $points = count((array) ($scan['points'] ?? []));

        return $points > 0 ? $points : 0;
    }

    /**
     * Adaptive, evidence-based scan profile. A fixed radius is not applied to
     * every business: service-area businesses sample a wider catchment than a
     * single storefront, while hotels and guest houses use a medium area.
     *
     * @param  array<string, mixed>  $business
     * @return array{radius_meters: int, grid_columns: int, grid_rows: int, surface: string, zoom: int, reason: string}
     */
    public function scanProfile(array $business): array
    {
        $category = mb_strtolower(trim((string) (
            $business['category']
            ?? data_get($business, 'primary_category.displayName', '')
        )));
        $model = mb_strtolower(trim((string) ($business['business_model'] ?? '')));
        $serviceArea = filled($business['service_area'] ?? null)
            || filled(data_get($business, 'service_area'))
            || is_array($business['service_area'] ?? null);
        $text = trim($category.' '.$model);
        $isServiceArea = $serviceArea || preg_match(self::SERVICE_AREA_PATTERN, $text) === 1;
        $isLodging = preg_match(self::LODGING_PATTERN, $text) === 1;

        [$radiusMeters, $reason] = match (true) {
            $isServiceArea => [5000, 'Service-area business: the scan samples a wider local catchment.'],
            $isLodging => [3000, 'Lodging business: the scan samples the surrounding visitor catchment.'],
            default => [1000, 'Storefront or visit-based business: the scan samples the immediate trade area.'],
        };

        return [
            'radius_meters' => $radiusMeters,
            'grid_columns' => (int) config('services.prospect_intelligence.geo_scan_grid_size', 10),
            'grid_rows' => (int) config('services.prospect_intelligence.geo_scan_grid_size', 10),
            'surface' => 'google_maps',
            'zoom' => DataForSeoClient::mapZoom(),
            'reason' => $reason,
        ];
    }

    /**
     * Per-keyword ranking intelligence over the sampled coordinate grid.
     *
     * @return array<int, array<string, mixed>>
     */
    public function perKeywordRankings(array $searchVisibility, ?array $scans = null): array
    {
        $scans ??= $this->authoritativeScans($searchVisibility)['current'];
        $scans = $scans === [] ? (array) data_get($searchVisibility, 'geographic', []) : $scans;

        return collect($scans)
            ->map(function (array $scan): array {
                $points = collect((array) ($scan['points'] ?? []));
                $valid = $points->filter(fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure');
                $positions = $valid->pluck('position')->filter(fn (mixed $position): bool => is_numeric($position))->map(fn (mixed $position): int => (int) $position);
                $validCount = $valid->count();
                $found = $positions->count();
                $topThree = $positions->filter(fn (int $position): bool => $position <= 3)->count();
                $topTen = $positions->filter(fn (int $position): bool => $position <= 10)->count();
                $notFound = $validCount - $found;
                $foundShare = $validCount > 0 ? $found / $validCount : null;
                $topThreeShare = $validCount > 0 ? $topThree / $validCount : null;
                $topTenShare = $validCount > 0 ? $topTen / $validCount : null;

                return [
                    'keyword' => (string) ($scan['keyword'] ?? ''),
                    'valid_points' => $validCount,
                    'provider_failures' => $points->where('status', 'provider_failure')->count(),
                    'found' => $found,
                    'not_found' => $notFound,
                    'top_three' => $topThree,
                    'top_ten' => $topTen,
                    'top_three_share' => $topThreeShare === null ? null : round(100 * $topThreeShare, 1),
                    'top_ten_share' => $topTenShare === null ? null : round(100 * $topTenShare, 1),
                    'found_share' => $foundShare === null ? null : round(100 * $foundShare, 1),
                    'best_position' => $positions->isEmpty() ? null : $positions->min(),
                    'average_observed_rank' => $positions->isEmpty() ? null : round($positions->avg(), 2),
                    'strength' => $this->rankingStrength($validCount, $found, $topThree, $topTen),
                    'weakness' => $this->rankingWeakness($validCount, $found, $topThree, $topTen),
                    'gap' => $this->rankingGap($validCount, $found, $topThree, $topTen),
                    'configuration' => $scan['configuration'] ?? $scan['request'] ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Deterministic near/far comparison for each sampled scan. This identifies
     * directional visibility patterns without changing a single measured
     * position; the AI can explain them but never reorder or reinterpret the
     * numbers as a ranking change.
     *
     * @return array<int, array<string, mixed>>
     */
    public function geographicPatterns(array $searchVisibility, ?array $scans = null): array
    {
        $scans ??= $this->authoritativeScans($searchVisibility)['current'];
        $scans = $scans === [] ? (array) data_get($searchVisibility, 'geographic', []) : $scans;

        return collect($scans)
            ->map(function (array $scan): array {
                $keyword = (string) ($scan['keyword'] ?? '');
                $points = collect((array) ($scan['points'] ?? []))
                    ->filter(fn (array $point): bool => ($point['status'] ?? null) !== 'provider_failure')
                    ->values();
                $center = $this->scanCenter($scan, $points);

                if ($points->count() < 6 || $center === null) {
                    return [
                        'keyword' => $keyword,
                        'pattern' => 'insufficient_evidence',
                        'reading' => 'Not enough valid sampled points to compare visibility near and farther from the business.',
                        'near' => null,
                        'far' => null,
                    ];
                }

                $withDistance = $points->map(fn (array $point): array => [
                    'point' => $point,
                    'distance' => $this->approximateDistance($center, (float) $point['lat'], (float) $point['lng']),
                ])->sortBy('distance')->values();
                $middle = (int) floor($withDistance->count() / 2);
                $near = $withDistance->slice(0, $middle);
                $far = $withDistance->slice($middle);
                $nearStats = $this->distanceBand($near);
                $farStats = $this->distanceBand($far);
                $foundGap = $nearStats['found_share'] === null || $farStats['found_share'] === null
                    ? null
                    : round($farStats['found_share'] - $nearStats['found_share'], 1);
                $topThreeGap = $nearStats['top_three_share'] === null || $farStats['top_three_share'] === null
                    ? null
                    : round($farStats['top_three_share'] - $nearStats['top_three_share'], 1);

                $pattern = match (true) {
                    $foundGap === null || $topThreeGap === null => 'insufficient_evidence',
                    abs($foundGap) < 15 && abs($topThreeGap) < 15 => 'similar_near_and_far',
                    $foundGap >= 15 || $topThreeGap >= 15 => 'stronger_with_distance',
                    $foundGap <= -15 || $topThreeGap <= -15 => 'stronger_near_the_business',
                    default => 'similar_near_and_far',
                };
                $readings = [
                    'stronger_with_distance' => 'The business was observed more often in the outer half of the sampled area than close to the listed location.',
                    'stronger_near_the_business' => 'The business was observed more often in the inner half of the sampled area than farther away.',
                    'similar_near_and_far' => 'Visibility was similar across the inner and outer halves of the sampled area.',
                    'insufficient_evidence' => 'Not enough valid sampled points to compare visibility near and farther from the business.',
                ];

                return [
                    'keyword' => $keyword,
                    'pattern' => $pattern,
                    'reading' => $readings[$pattern],
                    'found_share_gap_pp' => $foundGap,
                    'top_three_share_gap_pp' => $topThreeGap,
                    'near' => $nearStats,
                    'far' => $farStats,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $points
     * @return array<string, mixed>
     */
    private function distanceBand(Collection $points): array
    {
        $valid = $points->pluck('point')->values();
        $validCount = $valid->count();
        $positions = $valid->pluck('position')->filter(fn ($position): bool => is_numeric($position))->map(fn ($position): int => (int) $position);
        $found = $positions->count();
        $topThree = $positions->filter(fn (int $position): bool => $position <= 3)->count();
        $topTen = $positions->filter(fn (int $position): bool => $position <= 10)->count();

        return [
            'valid_points' => $validCount,
            'found' => $found,
            'top_three' => $topThree,
            'top_ten' => $topTen,
            'found_share' => $validCount > 0 ? round(100 * $found / $validCount, 1) : null,
            'top_three_share' => $validCount > 0 ? round(100 * $topThree / $validCount, 1) : null,
            'top_ten_share' => $validCount > 0 ? round(100 * $topTen / $validCount, 1) : null,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $points
     * @return array{0: float, 1: float}|null
     */
    private function scanCenter(array $scan, Collection $points): ?array
    {
        $center = data_get($scan, 'request.centre', data_get($scan, 'configuration.centre'));

        if (is_array($center) && is_numeric($center['lat'] ?? null) && is_numeric($center['lng'] ?? null)) {
            return [(float) $center['lat'], (float) $center['lng']];
        }

        $lats = $points->pluck('lat')->filter(fn ($lat): bool => is_numeric($lat));
        $lngs = $points->pluck('lng')->filter(fn ($lng): bool => is_numeric($lng));

        if ($lats->isEmpty() || $lngs->isEmpty()) {
            return null;
        }

        return [(float) $lats->avg(), (float) $lngs->avg()];
    }

    private function approximateDistance(array $center, float $lat, float $lng): float
    {
        $latDelta = ($lat - $center[0]) * 111320;
        $lngDelta = ($lng - $center[1]) * (111320 * max(0.001, cos(deg2rad($center[0]))));

        return sqrt($latDelta * $latDelta + $lngDelta * $lngDelta);
    }

    /**
     * Links verified offerings to their measured search visibility.
     *
     * @return array<string, mixed>
     */
    public function offeringRanking(ProspectReport $report): array
    {
        $rankings = collect($this->perKeywordRankings((array) $report->search_visibility))->keyBy('keyword');
        $inventory = $this->offeringInventory($report);
        $byKeyword = collect((array) data_get($report->search_demand, 'service_keyword_intelligence.by_keyword', []));

        $offerings = collect($inventory['verified'])->map(function (array $service) use ($rankings, $byKeyword): array {
            $name = (string) ($service['name'] ?? '');
            $id = (string) ($service['id'] ?? $this->canonicalOfferingId($name));
            $keywords = $this->keywordsForOffering($id, $name, $byKeyword, $rankings);
            $measured = $rankings->filter(fn (array $row): bool => in_array(mb_strtolower((string) $row['keyword']), $keywords, true))
                ->filter(fn (array $row): bool => ($row['valid_points'] ?? 0) > 0);
            $measuredKeywords = $measured->pluck('keyword')->values()->all();
            $validPoints = (int) $measured->sum('valid_points');

            if ($measured->isEmpty()) {
                $measurement = $keywords === [] ? 'lacking_keyword_evidence' : 'not_measured';

                return [
                    'offering_id' => $id,
                    'offering' => $name,
                    'evidence_status' => (string) ($service['status'] ?? 'not_evaluated'),
                    'evidence' => (array) ($service['evidence'] ?? []),
                    'keywords' => $keywords,
                    'measured_keywords' => [],
                    'measurement' => $measurement,
                    'status' => 'unmeasured',
                    'valid_points' => null,
                    'found' => null,
                    'top_three' => null,
                    'top_ten' => null,
                    'found_share' => null,
                    'top_three_share' => null,
                    'top_ten_share' => null,
                    'best_position' => null,
                ];
            }

            return [
                'offering_id' => $id,
                'offering' => $name,
                'evidence_status' => (string) ($service['status'] ?? 'not_evaluated'),
                'evidence' => (array) ($service['evidence'] ?? []),
                'keywords' => $keywords,
                'measured_keywords' => $measuredKeywords,
                'measurement' => 'measured',
                'valid_points' => $validPoints,
                'found' => (int) $measured->sum('found'),
                'top_three' => (int) $measured->sum('top_three'),
                'top_ten' => (int) $measured->sum('top_ten'),
                'found_share' => round(100 * (int) $measured->sum('found') / $validPoints, 1),
                'top_three_share' => round(100 * (int) $measured->sum('top_three') / $validPoints, 1),
                'top_ten_share' => round(100 * (int) $measured->sum('top_ten') / $validPoints, 1),
                'best_position' => $measured->pluck('best_position')->filter()->min(),
                'status' => $this->offeringStatus(
                    $validPoints,
                    (int) $measured->sum('found'),
                    (int) $measured->sum('top_three'),
                    (int) $measured->sum('top_ten'),
                ),
            ];
        })->values()->all();

        $candidateOfferings = collect($inventory['candidates'])->map(fn (array $service): array => [
            'offering_id' => (string) ($service['id'] ?? $this->canonicalOfferingId((string) ($service['name'] ?? ''))),
            'offering' => (string) ($service['name'] ?? ''),
            'evidence_status' => (string) ($service['status'] ?? 'possible_confirmation'),
            'evidence' => (array) ($service['evidence'] ?? []),
            'measurement' => 'unconfirmed',
            'status' => 'unconfirmed',
        ])->values()->all();

        return [
            'offerings' => $offerings,
            'candidate_offerings' => $candidateOfferings,
            'category' => $this->categoryVisibility($rankings),
        ];
    }

    /**
     * Candidate offerings are hypotheses; they must never appear in the
     * verified-offering visibility section.
     *
     * @return array{verified: array<int, array<string, mixed>>, candidates: array<int, array<string, mixed>>}
     */
    private function offeringInventory(ProspectReport $report): array
    {
        $inventory = (array) $report->service_inventory;
        $verifiedStatuses = ['not_evaluated', 'existing_appropriate', 'missing', 'needs_improvement'];
        $candidateStatuses = ['possible_confirmation', 'market_opportunity'];

        $verified = collect((array) ($inventory['confirmed_offerings'] ?? []));

        if ($verified->isEmpty()) {
            $verified = collect((array) ($inventory['services'] ?? []))
                ->whereIn('status', $verifiedStatuses);
        }

        $candidates = collect((array) ($inventory['candidate_offerings'] ?? []));

        if ($candidates->isEmpty()) {
            $candidates = collect((array) ($inventory['services'] ?? []))
                ->whereIn('status', $candidateStatuses);
        }

        $unique = fn (Collection $rows): array => $rows
            ->filter(fn (array $service): bool => filled($service['name'] ?? null))
            ->unique(fn (array $service): string => (string) ($service['id'] ?? $this->canonicalOfferingId((string) $service['name'])))
            ->values()
            ->all();

        return [
            'verified' => $unique($verified),
            'candidates' => $unique($candidates),
        ];
    }

    /**
     * Confirmed-offering keywords come from the already-computed service
     * keyword links. A direct full-name match is the only fallback for older
     * retained research; keyword fragments are never promoted into offerings.
     *
     * @param  Collection<int, array<string, mixed>>  $byKeyword
     * @param  Collection<int, array<string, mixed>>  $rankings
     * @return array<int, string>
     */
    private function keywordsForOffering(string $id, string $name, Collection $byKeyword, Collection $rankings): array
    {
        $slug = $this->canonicalOfferingId($name);
        $linked = $byKeyword
            ->filter(fn (array $entry): bool => ($entry['relation'] ?? null) === 'confirmed_offering'
                && in_array((string) ($entry['service_key'] ?? ''), [$id, $slug], true))
            ->pluck('keyword')
            ->filter()
            ->map(fn ($keyword): string => mb_strtolower((string) $keyword))
            ->unique()
            ->values();

        if ($linked->isNotEmpty()) {
            return $linked->all();
        }

        if ($name === '') {
            return [];
        }

        $normalizedName = mb_strtolower(trim((string) Str::ascii($name)));

        return $rankings->keys()
            ->filter(fn ($keyword): bool => str_contains(mb_strtolower((string) Str::ascii($keyword)), $normalizedName)
                || str_contains($normalizedName, mb_strtolower((string) Str::ascii($keyword))))
            ->map(fn ($keyword): string => mb_strtolower((string) $keyword))
            ->values()
            ->all();
    }

    private function canonicalOfferingId(string $name): string
    {
        $slug = Str::slug(Str::ascii($name), '-');

        return $slug === '' ? 'offering' : $slug;
    }

    /**
     * Small shares keep one decimal so 1 of 147 reads 0.7%, not 1%.
     */
    private function percent(int $part, int $whole): int|float
    {
        $percent = ($part / $whole) * 100;

        return $percent > 0 && $percent < 10 && round($percent, 1) !== round($percent) ? round($percent, 1) : (int) round($percent);
    }

    private function rankingStrength(int $valid, int $found, int $topThree, int $topTen): string
    {
        if ($valid === 0) {
            return 'No valid sampled measurements';
        }

        if ($topThree >= 0.5 * $valid && $found >= 0.75 * $valid) {
            return 'Strong local presence';
        }

        if ($topTen >= 0.5 * $valid && $found >= 0.5 * $valid) {
            return 'Consistent visibility';
        }

        return $found > 0 ? 'Occasional visibility' : 'Not observed in sampled results';
    }

    private function rankingWeakness(int $valid, int $found, int $topThree, int $topTen): ?string
    {
        if ($valid === 0) {
            return 'There are no valid sampled measurements for this search.';
        }

        if ($found < 0.5 * $valid) {
            return 'The business was not found in the majority of sampled points.';
        }

        if ($found >= 0.75 * $valid && $topThree < 0.34 * $valid) {
            return 'The business appears often but rarely reaches the top three.';
        }

        return null;
    }

    private function rankingGap(int $valid, int $found, int $topThree, int $topTen): ?string
    {
        if ($valid === 0 || $found < 0.5 * $valid) {
            return 'A meaningful visibility gap exists across the sampled area.';
        }

        if ($topThree < 0.34 * $valid && $topTen >= 0.5 * $valid) {
            return 'Opportunity: improve top-three presence while maintaining top-ten coverage.';
        }

        return null;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rankings
     */
    private function categoryVisibility(Collection $rankings): array
    {
        $valid = $rankings->sum('valid_points');
        $found = $rankings->sum('found');
        $topThree = $rankings->sum('top_three');
        $topTen = $rankings->sum('top_ten');

        return [
            'valid_points' => $valid,
            'found' => $found,
            'top_three' => $topThree,
            'top_ten' => $topTen,
            'found_share' => $valid > 0 ? round(100 * $found / $valid, 1) : null,
            'top_three_share' => $valid > 0 ? round(100 * $topThree / $valid, 1) : null,
            'top_ten_share' => $valid > 0 ? round(100 * $topTen / $valid, 1) : null,
        ];
    }

    private function offeringStatus(int $valid, int $found, int $topThree, int $topTen): string
    {
        if ($valid === 0) {
            return 'unmeasured';
        }

        if ($topThree >= 0.5 * $valid && $found >= 0.6 * $valid) {
            return 'strong';
        }

        if ($found < 0.5 * $valid) {
            return 'weak';
        }

        return 'potential';
    }
}
