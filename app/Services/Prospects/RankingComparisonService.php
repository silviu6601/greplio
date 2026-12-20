<?php

namespace App\Services\Prospects;

use Illuminate\Support\Collection;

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
        $left = collect(data_get($baseline, 'points', []));
        $right = collect(data_get($followUp, 'points', []));
        $leftIndex = $this->indexByCell($left);
        $rightIndex = $this->indexByCell($right);
        $leftKeys = array_keys($leftIndex);
        $rightKeys = array_keys($rightIndex);
        $pairedKeys = array_values(array_intersect($leftKeys, $rightKeys));
        $cellChanges = [];

        foreach ($pairedKeys as $key) {
            $before = $leftIndex[$key];
            $after = $rightIndex[$key];
            $beforePosition = is_numeric($before['position'] ?? null) ? (int) $before['position'] : null;
            $afterPosition = is_numeric($after['position'] ?? null) ? (int) $after['position'] : null;

            if ($beforePosition === $afterPosition) {
                continue;
            }

            $cellChanges[] = [
                'cell' => $key,
                'baseline_lat' => $this->pointCoordinate($before, 'lat'),
                'baseline_lng' => $this->pointCoordinate($before, 'lng'),
                'follow_up_lat' => $this->pointCoordinate($after, 'lat'),
                'follow_up_lng' => $this->pointCoordinate($after, 'lng'),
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
            'matched_cells' => count($pairedKeys),
            'unmatched_baseline_cells' => array_values(array_diff($leftKeys, $rightKeys)),
            'unmatched_follow_up_cells' => array_values(array_diff($rightKeys, $leftKeys)),
            'duplicate_baseline_cells' => $this->duplicateCellKeys($left),
            'duplicate_follow_up_cells' => $this->duplicateCellKeys($right),
            'changed_cells' => count($cellChanges),
            'cell_changes' => array_slice($cellChanges, 0, 25),
            'interpretation_guard' => 'Movement describes a repeat measurement, not proof that any profile change caused the difference.',
        ];
    }

    /**
     * Index one scan's points by a stable, unambiguous cell identity.
     *
     * New measurements carry explicit row/column identities. Historical
     * measurements are reconciled by their exact persisted coordinates
     * rounded to five decimals: that is a bounded (sub-metre) one-to-one
     * tolerance that can only collapse the documented 0.000001 rounding drift
     * between two otherwise identical grids. It cannot merge genuinely
     * different grid locations because grid spacing is several orders of
     * magnitude larger than the tolerance.
     *
     * @param  Collection<int, array<string, mixed>>  $points
     * @return array<string, array<string, mixed>>
     */
    private function indexByCell(Collection $points): array
    {
        $indexed = [];

        foreach ($points as $point) {
            $key = $this->cellKey($point);

            if (array_key_exists($key, $indexed)) {
                continue;
            }

            $indexed[$key] = $point;
        }

        return $indexed;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $points
     * @return array<int, string>
     */
    private function duplicateCellKeys(Collection $points): array
    {
        return $points
            ->map(fn (array $point): string => $this->cellKey($point))
            ->duplicates()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $point
     */
    private function pointCoordinate(array $point, string $axis): ?float
    {
        $value = data_get($point, $axis);

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @param  array<string, mixed>  $point
     */
    private function cellKey(array $point): string
    {
        $row = data_get($point, 'row');
        $column = data_get($point, 'column');

        if (is_int($row) && is_int($column)) {
            return sprintf('r%d-c%d', $row, $column);
        }

        $lat = data_get($point, 'lat');
        $lng = data_get($point, 'lng');

        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return sprintf('%s,%s', (string) $lat, (string) $lng);
        }

        return sprintf('%s,%s', number_format((float) $lat, 5, '.', ''), number_format((float) $lng, 5, '.', ''));
    }

    private function nullableIntDelta(mixed $baseline, mixed $followUp): ?int
    {
        if (! is_int($baseline) || ! is_int($followUp)) {
            return null;
        }

        return $followUp - $baseline;
    }
}
