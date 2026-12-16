<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Collection;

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

    private const SERVICE_AREA_PATTERN = '/\b(plumb|hvac|heating|cooling|air conditioning|electric|roof|contractor|repair|cleaning|landscap|pest|locksmith|moving|painter|towing|delivery|mobile|service area|travels to)\b/iu';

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
        $searchDepth = (int) ($searchVisibility['search_depth'] ?? 20);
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
        return $this->compute((array) $report->search_visibility);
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
            'grid_columns' => 7,
            'grid_rows' => 7,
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
    public function perKeywordRankings(array $searchVisibility): array
    {
        return collect((array) data_get($searchVisibility, 'geographic', []))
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
     * Links verified offerings to their measured search visibility.
     *
     * @return array<string, mixed>
     */
    public function offeringRanking(ProspectReport $report): array
    {
        $rankings = collect($this->perKeywordRankings((array) $report->search_visibility))->keyBy('keyword');
        $services = collect((array) data_get($report->search_demand, 'service_keyword_intelligence.by_service', []));

        if ($services->isEmpty()) {
            return [
                'offerings' => [],
                'category' => $this->categoryVisibility($rankings),
            ];
        }

        $offerings = $services->map(function (array $service) use ($rankings): array {
            $keywords = array_values(array_filter((array) ($service['keywords'] ?? [])));
            $measured = $rankings->only(array_map('strval', $keywords))->filter(fn (array $row): bool => ($row['valid_points'] ?? 0) > 0);

            return [
                'offering' => (string) ($service['offering'] ?? ''),
                'keywords' => $keywords,
                'measured_keywords' => $measured->pluck('keyword')->values()->all(),
                'valid_points' => $measured->sum('valid_points'),
                'found' => $measured->sum('found'),
                'top_three' => $measured->sum('top_three'),
                'top_ten' => $measured->sum('top_ten'),
                'found_share' => $measured->sum('valid_points') > 0 ? round(100 * $measured->sum('found') / $measured->sum('valid_points'), 1) : null,
                'top_three_share' => $measured->sum('valid_points') > 0 ? round(100 * $measured->sum('top_three') / $measured->sum('valid_points'), 1) : null,
                'top_ten_share' => $measured->sum('valid_points') > 0 ? round(100 * $measured->sum('top_ten') / $measured->sum('valid_points'), 1) : null,
                'best_position' => $measured->pluck('best_position')->filter()->min(),
                'status' => $measured->isEmpty() ? 'unmeasured' : $this->offeringStatus($measured->sum('valid_points'), $measured->sum('found'), $measured->sum('top_three'), $measured->sum('top_ten')),
            ];
        })->values()->all();

        return [
            'offerings' => $offerings,
            'category' => $this->categoryVisibility($rankings),
        ];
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
