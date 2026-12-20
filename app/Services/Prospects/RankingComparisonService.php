<?php

namespace App\Services\Prospects;

/**
 * Deterministic comparison of two bounded Maps ranking scans.
 *
 * A comparison is only produced when the two measurements share the same
 * configuration fingerprint (business identity, query, centre, grid, depth,
 * language, zoom and measurement version). When the configurations differ,
 * the caller receives an explicit incompatibility reason instead of a
 * fabricated before/after number.
 */
class RankingComparisonService
{
    /**
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $followUp
     * @return array<string, mixed>
     */
    public function compare(array $baseline, array $followUp): array
    {
        $reasons = $this->incompatibilityReasons($baseline, $followUp);

        if ($reasons !== []) {
            return [
                'comparable' => false,
                'incompatibility_reasons' => $reasons,
                'baseline' => null,
                'follow_up' => null,
                'movement' => null,
            ];
        }

        $baselineMetrics = app(LocalVisibilityService::class)->compute(['geographic' => [$baseline]]);
        $followUpMetrics = app(LocalVisibilityService::class)->compute(['geographic' => [$followUp]]);
        $movement = $this->movement($baseline, $followUp, $baselineMetrics, $followUpMetrics);

        return [
            'comparable' => true,
            'incompatibility_reasons' => [],
            'baseline' => $this->summary($baseline, $baselineMetrics),
            'follow_up' => $this->summary($followUp, $followUpMetrics),
            'movement' => $movement,
        ];
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $followUp
     * @return array<int, string>
     */
    public function incompatibilityReasons(array $baseline, array $followUp): array
    {
        $reasons = [];
        $left = data_get($baseline, 'configuration', []);
        $right = data_get($followUp, 'configuration', []);

        if ((string) data_get($left, 'fingerprint') !== (string) data_get($right, 'fingerprint')) {
            $reasons[] = 'The two scans used different measurement configurations, so they cannot be compared as before and after.';
        }

        if (blank(data_get($baseline, 'observed_at')) || blank(data_get($followUp, 'observed_at'))) {
            $reasons[] = 'Both scans need a measurement timestamp before they can be compared.';
        }

        return $reasons;
    }

    /**
     * @param  array<string, mixed>  $scan
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    private function summary(array $scan, array $metrics): array
    {
        return [
            'observed_at' => data_get($scan, 'observed_at'),
            'configuration_fingerprint' => data_get($scan, 'configuration.fingerprint'),
            'valid_observations' => $metrics['valid_observations'],
            'provider_failures' => $metrics['provider_failures'],
            'found_observations' => $metrics['found_observations'],
            'not_found_within_sampled_depth' => $metrics['not_found_within_sampled_depth'],
            'top_three_observations' => $metrics['top_three_observations'],
            'top_ten_observations' => $metrics['top_ten_observations'],
            'visibility_percent' => $metrics['score'],
            'best_position' => $metrics['best_position'],
            'average_observed_rank' => $metrics['average_observed_rank'],
            'search_depth' => $metrics['search_depth'],
        ];
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $followUp
     * @param  array<string, mixed>  $baselineMetrics
     * @param  array<string, mixed>  $followUpMetrics
     * @return array<string, mixed>
     */
    private function movement(array $baseline, array $followUp, array $baselineMetrics, array $followUpMetrics): array
    {
        $cellChanges = [];
        $left = collect(data_get($baseline, 'points', []));
        $right = collect(data_get($followUp, 'points', []));
        $keys = $left->map(fn (array $point): string => $this->cellKey($point))->unique()->values()->all();

        foreach ($keys as $key) {
            $before = $left->first(fn (array $point): bool => $this->cellKey($point) === $key);
            $after = $right->first(fn (array $point): bool => $this->cellKey($point) === $key);

            if ($before === null || $after === null) {
                continue;
            }

            $beforePosition = is_numeric($before['position'] ?? null) ? (int) $before['position'] : null;
            $afterPosition = is_numeric($after['position'] ?? null) ? (int) $after['position'] : null;

            if ($beforePosition === $afterPosition) {
                continue;
            }

            $cellChanges[] = [
                'cell' => $key,
                'baseline_position' => $beforePosition,
                'follow_up_position' => $afterPosition,
                'delta' => $beforePosition === null || $afterPosition === null
                    ? null
                    : $afterPosition - $beforePosition,
            ];
        }

        return [
            'visibility_points_delta' => $followUpMetrics['score'] === null || $baselineMetrics['score'] === null
                ? null
                : round($followUpMetrics['score'] - $baselineMetrics['score'], 2),
            'top_three_observations_delta' => $followUpMetrics['top_three_observations'] - $baselineMetrics['top_three_observations'],
            'top_ten_observations_delta' => $followUpMetrics['top_ten_observations'] - $baselineMetrics['top_ten_observations'],
            'found_observations_delta' => $followUpMetrics['found_observations'] - $baselineMetrics['found_observations'],
            'average_rank_delta' => $followUpMetrics['average_observed_rank'] === null || $baselineMetrics['average_observed_rank'] === null
                ? null
                : round($followUpMetrics['average_observed_rank'] - $baselineMetrics['average_observed_rank'], 2),
            'best_position_delta' => $this->nullableIntDelta($baselineMetrics['best_position'], $followUpMetrics['best_position']),
            'changed_cells' => count($cellChanges),
            'cell_changes' => array_slice($cellChanges, 0, 25),
            'interpretation_guard' => 'Movement describes a repeat measurement, not proof that any profile change caused the difference.',
        ];
    }

    /**
     * @param  array<string, mixed>  $point
     */
    private function cellKey(array $point): string
    {
        return sprintf('%s,%s', data_get($point, 'lat'), data_get($point, 'lng'));
    }

    private function nullableIntDelta(mixed $baseline, mixed $followUp): ?int
    {
        if (! is_int($baseline) || ! is_int($followUp)) {
            return null;
        }

        return $followUp - $baseline;
    }
}
