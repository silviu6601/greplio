<?php

namespace App\Services\Prospects;

use DateTimeImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Deterministic comparison of two bounded Maps ranking scans.
 *
 * A comparison is only produced when the two measurements share the same
 * configuration fingerprint (business identity, query, centre, grid, depth,
 * language, zoom and measurement version) and the same complete grid-cell
 * identity set. When the configurations differ, the caller receives an
 * explicit incompatibility reason instead of a fabricated before/after number.
 *
 * Rankings are never invented for failed or unavailable observations: a
 * provider failure, an unexecuted point and a not-found result are distinct
 * and are never converted into a numeric ranking position.
 */
class RankingComparisonService
{
    /**
     * A bounded (sub-metre) one-to-one coordinate tolerance used only for
     * historical measurements that never persisted an explicit row/column
     * identity. Five decimal places is ~1.1 m, several orders of magnitude
     * smaller than any supported grid spacing, so it can collapse the
     * documented 0.000001 rounding drift without ever merging two genuinely
     * different grid locations.
     */
    private const COORDINATE_DECIMALS = 5;

    private const FOUND = 'found';

    private const NOT_FOUND = 'not_found';

    private const FAILED = 'provider_failure';

    private const UNAVAILABLE = 'unavailable';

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
        $leftConfig = (array) data_get($baseline, 'configuration', []);
        $rightConfig = (array) data_get($followUp, 'configuration', []);
        $leftFingerprint = (string) data_get($leftConfig, 'fingerprint', '');
        $rightFingerprint = (string) data_get($rightConfig, 'fingerprint', '');

        if ($leftFingerprint === '' || $rightFingerprint === '') {
            $reasons[] = 'Both scans need a measurement configuration fingerprint before they can be compared.';
        } elseif (! hash_equals($leftFingerprint, $rightFingerprint)) {
            $reasons[] = 'The two scans used different measurement configurations, so they cannot be compared as before and after.';
        }

        $leftTimestamp = $this->parseTimestamp(data_get($baseline, 'observed_at'));
        $rightTimestamp = $this->parseTimestamp(data_get($followUp, 'observed_at'));

        if ($leftTimestamp === null || $rightTimestamp === null) {
            $reasons[] = 'Both scans need a valid measurement timestamp before they can be compared.';
        } elseif ($leftTimestamp > $rightTimestamp) {
            $reasons[] = 'The follow-up scan predates the baseline scan, so the chronology is reversed.';
        }

        return array_values(array_unique([...$reasons, ...$this->gridIncompatibilityReasons($baseline, $followUp)]));
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $followUp
     * @return array<int, string>
     */
    private function gridIncompatibilityReasons(array $baseline, array $followUp): array
    {
        $reasons = [];
        $left = collect((array) data_get($baseline, 'points', []));
        $right = collect((array) data_get($followUp, 'points', []));
        $leftDims = $this->gridDimensions($baseline);
        $rightDims = $this->gridDimensions($followUp);

        if ($leftDims !== null && $rightDims !== null && $leftDims !== $rightDims) {
            $reasons[] = 'The two scans sampled different grid geometries and cannot be compared cell by cell.';
        }

        foreach (['baseline' => $left, 'follow-up' => $right] as $label => $points) {
            if ($points->isEmpty()) {
                $reasons[] = "The {$label} scan contains no measurement points.";

                continue;
            }

            $duplicates = $this->duplicateCellKeys($points);

            if ($duplicates !== []) {
                $reasons[] = "The {$label} scan repeats grid cell identities: ".implode(', ', array_slice($duplicates, 0, 5)).'.';
            }
        }

        $expected = $leftDims !== null ? $leftDims['rows'] * $leftDims['columns'] : null;

        if ($expected !== null && ($left->count() !== $expected || $right->count() !== $expected)) {
            $reasons[] = 'The scans do not contain every planned grid cell, so a one-to-one comparison cannot be produced.';
        }

        $leftKeys = array_keys($this->indexByCell($left));
        $rightKeys = array_keys($this->indexByCell($right));
        $unmatchedLeft = array_values(array_diff($leftKeys, $rightKeys));
        $unmatchedRight = array_values(array_diff($rightKeys, $leftKeys));

        if ($unmatchedLeft !== [] || $unmatchedRight !== []) {
            $reasons[] = 'The two scans do not contain the same grid cells, so the missing observations are excluded from a one-to-one comparison.';
        }

        if ($reasons === [] && $this->usesExplicitIdentity($left) && $this->usesExplicitIdentity($right)) {
            $reasons = $this->coordinateScopeReasons($left, $right);
        }

        return $reasons;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $left
     * @param  Collection<int, array<string, mixed>>  $right
     * @return array<int, string>
     */
    private function coordinateScopeReasons(Collection $left, Collection $right): array
    {
        $rightIndex = $this->indexByCell($right);
        $mismatched = 0;

        foreach ($this->indexByCell($left) as $key => $before) {
            $after = $rightIndex[$key] ?? null;

            if ($after !== null && ! $this->sameLocation($before, $after)) {
                $mismatched++;
            }
        }

        return $mismatched > 0
            ? ["{$mismatched} shared grid identities point at materially different coordinates, so the geographic scopes do not match."]
            : [];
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
        $left = collect((array) data_get($baseline, 'points', []));
        $right = collect((array) data_get($followUp, 'points', []));
        $leftIndex = $this->indexByCell($left);
        $rightIndex = $this->indexByCell($right);
        $pairedKeys = array_values(array_intersect(array_keys($leftIndex), array_keys($rightIndex)));
        $cellChanges = [];
        $unchangedCells = [];
        $counts = [
            'improved_cells' => 0,
            'declined_cells' => 0,
            'unchanged_cells' => 0,
            'newly_found_cells' => 0,
            'no_longer_found_cells' => 0,
            'unavailable_cells' => 0,
        ];

        foreach ($pairedKeys as $key) {
            $before = $leftIndex[$key];
            $after = $rightIndex[$key];
            $beforeState = $this->observationState($before);
            $afterState = $this->observationState($after);
            $beforePosition = $this->numericPosition($before);
            $afterPosition = $this->numericPosition($after);

            if (in_array(self::FAILED, [$beforeState, $afterState], true)
                || in_array(self::UNAVAILABLE, [$beforeState, $afterState], true)) {
                $counts['unavailable_cells']++;

                continue;
            }

            $kind = match (true) {
                $beforeState === self::NOT_FOUND && $afterState === self::FOUND => 'newly_found',
                $beforeState === self::FOUND && $afterState === self::NOT_FOUND => 'no_longer_found',
                $beforeState === self::FOUND && $afterState === self::FOUND && $afterPosition < $beforePosition => 'improved',
                $beforeState === self::FOUND && $afterState === self::FOUND && $afterPosition > $beforePosition => 'declined',
                default => 'unchanged',
            };
            $counts["{$kind}_cells"]++;

            if ($kind === 'unchanged') {
                $unchangedCells[] = $key;

                continue;
            }

            $cellChanges[] = [
                'cell' => $key,
                'baseline_lat' => $this->pointCoordinate($before, 'lat'),
                'baseline_lng' => $this->pointCoordinate($before, 'lng'),
                'follow_up_lat' => $this->pointCoordinate($after, 'lat'),
                'follow_up_lng' => $this->pointCoordinate($after, 'lng'),
                'baseline_state' => $beforeState,
                'follow_up_state' => $afterState,
                'baseline_position' => $beforePosition,
                'follow_up_position' => $afterPosition,
                'movement' => $kind,
                'delta' => $beforePosition === null || $afterPosition === null
                    ? null
                    : $afterPosition - $beforePosition,
            ];
        }

        $leftKeys = array_keys($leftIndex);
        $rightKeys = array_keys($rightIndex);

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
            ...$counts,
            'changed_cells' => count($cellChanges),
            'cell_changes' => $cellChanges,
            'unchanged_cell_ids' => $unchangedCells,
            'interpretation_guard' => 'Movement describes a repeat measurement, not proof that any profile change caused the difference. Provider failures and unavailable observations are never counted as ranking movement.',
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $points
     * @return array<string, array<string, mixed>>
     */
    private function indexByCell(Collection $points): array
    {
        $indexed = [];

        foreach ($points as $point) {
            $indexed[$this->cellKey($point)] = $point;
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
     * @param  Collection<int, array<string, mixed>>  $points
     */
    private function usesExplicitIdentity(Collection $points): bool
    {
        return $points->contains(fn (array $point): bool => $this->hasGridIdentity($point));
    }

    /**
     * @param  array<string, mixed>  $scan
     * @return array{rows: int, columns: int}|null
     */
    private function gridDimensions(array $scan): ?array
    {
        $configuration = (array) data_get($scan, 'configuration', []);
        $rows = (int) (data_get($configuration, 'grid_rows') ?? data_get($scan, 'grid.rows') ?? 0);
        $columns = (int) (data_get($configuration, 'grid_columns') ?? data_get($scan, 'grid.columns') ?? 0);

        if ($rows > 0 && $columns > 0) {
            return ['rows' => $rows, 'columns' => $columns];
        }

        $points = collect((array) data_get($scan, 'points', []));

        if ($points->isEmpty() || ! $this->usesExplicitIdentity($points)) {
            return null;
        }

        return [
            'rows' => (int) $points->max('row') + 1,
            'columns' => (int) $points->max('column') + 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $point
     */
    private function hasGridIdentity(array $point): bool
    {
        $row = data_get($point, 'row');
        $column = data_get($point, 'column');

        return $row !== null && $column !== null;
    }

    /**
     * @param  array<string, mixed>  $point
     */
    private function observationState(array $point): string
    {
        $status = mb_strtolower((string) ($point['state'] ?? $point['status'] ?? ''));

        if (in_array($status, ['provider_failure', 'failed', 'error'], true)) {
            return self::FAILED;
        }

        if ($status === 'observed' || $status === 'not_observed_within_sampled_depth') {
            return $this->numericPosition($point) !== null ? self::FOUND : self::NOT_FOUND;
        }

        return self::UNAVAILABLE;
    }

    /**
     * @param  array<string, mixed>  $point
     */
    private function numericPosition(array $point): ?int
    {
        $position = data_get($point, 'position');

        return is_numeric($position) ? (int) $position : null;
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
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function sameLocation(array $before, array $after): bool
    {
        foreach (['lat', 'lng'] as $axis) {
            $left = $this->pointCoordinate($before, $axis);
            $right = $this->pointCoordinate($after, $axis);

            if ($left === null || $right === null) {
                return false;
            }

            if (abs($left - $right) > (0.5 * (10 ** -self::COORDINATE_DECIMALS))) {
                return false;
            }
        }

        return true;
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
            return sprintf('missing:%s,%s', (string) $lat, (string) $lng);
        }

        return sprintf(
            'coord:%s,%s',
            number_format((float) $lat, self::COORDINATE_DECIMALS, '.', ''),
            number_format((float) $lng, self::COORDINATE_DECIMALS, '.', ''),
        );
    }

    private function nullableIntDelta(mixed $baseline, mixed $followUp): ?int
    {
        if (! is_int($baseline) || ! is_int($followUp)) {
            return null;
        }

        return $followUp - $baseline;
    }

    private function parseTimestamp(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable(trim($value));
        } catch (Throwable) {
            return null;
        }
    }
}
