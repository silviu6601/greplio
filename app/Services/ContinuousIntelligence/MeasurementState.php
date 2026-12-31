<?php

namespace App\Services\ContinuousIntelligence;

/**
 * One interpretation of a geographic measurement, shared by the planner, the
 * merger, the keyword lifecycle and the customer screens. A point is only a
 * successful observation when its status is exactly `observed`; pending,
 * unavailable and malformed points are never counted as successes.
 */
class MeasurementState
{
    public const OBSERVED = 'observed';

    public const PROVIDER_FAILURE = 'provider_failure';

    /**
     * @param  array<string, mixed>  $scan
     * @return array<int, array<string, mixed>>
     */
    public static function observedPoints(array $scan): array
    {
        return array_values(array_filter(
            (array) ($scan['points'] ?? []),
            fn (array $point): bool => ($point['status'] ?? null) === self::OBSERVED,
        ));
    }

    /** @param  array<string, mixed>  $scan */
    public static function usablePoints(array $scan): int
    {
        return count(self::observedPoints($scan));
    }

    /** @param  array<string, mixed>  $scan */
    public static function failedPoints(array $scan): int
    {
        return count(array_filter(
            (array) ($scan['points'] ?? []),
            fn (array $point): bool => ($point['status'] ?? null) === self::PROVIDER_FAILURE,
        ));
    }

    /** @param  array<string, mixed>  $scan */
    public static function isMeasured(array $scan): bool
    {
        return self::usablePoints($scan) > 0;
    }

    /**
     * How many observed points hold a numeric position within a bound.
     *
     * @param  array<string, mixed>  $scan
     */
    public static function within(array $scan, int $bound): int
    {
        return count(array_filter(
            self::observedPoints($scan),
            fn (array $point): bool => ($point['position'] ?? null) !== null && (int) $point['position'] <= $bound,
        ));
    }

    /**
     * @param  array<string, mixed>  $scan
     * @return array{requested: int, observed: int, failed: int, top3: int, top10: int, found: bool}
     */
    public static function summary(array $scan): array
    {
        $points = (array) ($scan['points'] ?? []);
        $observed = self::observedPoints($scan);

        return [
            'requested' => count($points),
            'observed' => count($observed),
            'failed' => count($points) - count($observed),
            'top3' => count(array_filter($observed, fn (array $p): bool => ($p['position'] ?? null) !== null && (int) $p['position'] <= 3)),
            'top10' => count(array_filter($observed, fn (array $p): bool => ($p['position'] ?? null) !== null && (int) $p['position'] <= 10)),
            'found' => collect($observed)->contains(fn (array $p): bool => ($p['position'] ?? null) !== null),
        ];
    }
}
