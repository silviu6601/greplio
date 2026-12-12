<?php

namespace App\Services\Prospects;

use App\Models\ProspectReport;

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
     * Small shares keep one decimal so 1 of 147 reads 0.7%, not 1%.
     */
    private function percent(int $part, int $whole): int|float
    {
        $percent = ($part / $whole) * 100;

        return $percent > 0 && $percent < 10 && round($percent, 1) !== round($percent) ? round($percent, 1) : (int) round($percent);
    }
}
