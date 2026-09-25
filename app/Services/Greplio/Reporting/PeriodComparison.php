<?php

namespace App\Services\Greplio\Reporting;

/**
 * Shared period-over-period comparison rules for every Greplio statistics
 * surface (compact Portfolio snapshot, per-location detail, Performance matrix).
 *
 * One implementation of the honest delta contract:
 *  - previous > 0             → a normal percentage change is allowed
 *  - previous = 0, current >0 → "+N" (never an invented / infinite percentage)
 *  - previous = 0, current =0 → "No change"
 *  - current = 0, previous >0 → the previous baseline is always stated
 *
 * Direction semantics are per metric, never inferred from the sign alone: a
 * rise in 1-star reviews is not good news, a quiet QR period is not a failure.
 */
final class PeriodComparison
{
    public const HIGHER_IS_BETTER = 'higher_is_better';

    public const LOWER_IS_BETTER = 'lower_is_better';

    public const NEUTRAL = 'neutral';

    public const SNAPSHOT = 'snapshot';

    public const MATERIAL_ATTRITION = 0.05;

    public static function percentChange(int $current, int $previous): ?float
    {
        if ($previous === 0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    public static function signedPercent(?float $percent): ?string
    {
        if ($percent === null) {
            return null;
        }

        return ($percent > 0 ? '+' : ($percent < 0 ? '−' : '')).number_format(abs($percent), 1, '.', '').'%';
    }

    public static function direction(?int $delta, float $materialAt = 0.5): string
    {
        if ($delta === null || abs($delta) < $materialAt) {
            return 'flat';
        }

        return $delta > 0 ? 'up' : 'down';
    }

    /**
     * Evaluative tone for a metric delta. Only metrics whose direction is
     * genuinely good/bad get colour; everything else stays neutral.
     */
    public static function semantic(string $directionSemantics, ?int $delta, float $materialAt = 0.5): string
    {
        if ($delta === null || abs($delta) < $materialAt) {
            return 'neutral';
        }

        return match ($directionSemantics) {
            self::HIGHER_IS_BETTER => $delta > 0 ? 'positive' : 'warning',
            self::LOWER_IS_BETTER => $delta > 0 ? 'warning' : 'positive',
            default => 'neutral',
        };
    }

    /**
     * Compact cell change copy used by the Performance matrix.
     */
    public static function compactChange(int $current, int $previous, float $materialAt = 0.5): string
    {
        if ($previous === 0 && $current === 0) {
            return __('No change');
        }

        if ($previous === 0) {
            return '+'.number_format($current);
        }

        if ($current === 0) {
            return __(':previous previous period', ['previous' => number_format($previous)]);
        }

        $delta = $current - $previous;

        if (abs($delta) < $materialAt) {
            return __('No change');
        }

        $percent = self::percentChange($current, $previous);
        $sign = $delta > 0 ? '+' : '−';

        if ($percent !== null && abs($percent) >= self::MATERIAL_ATTRITION) {
            return $sign.number_format(abs($delta)).' · '.(string) self::signedPercent($percent);
        }

        return $sign.number_format(abs($delta));
    }
}
