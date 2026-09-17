<?php

namespace App\Constants;

/**
 * Step 27A — the reportability verdict.
 *
 * This is a judgement about EVIDENCE, not about how unpleasant the review is:
 * STRONG_CASE means the review text itself shows a credible current Google
 * policy problem. No numeric confidence score is customer-facing.
 */
class ReportabilityVerdict
{
    public const STRONG_CASE = 'STRONG_CASE';

    public const POSSIBLE_CASE = 'POSSIBLE_CASE';

    public const NOT_ENOUGH_EVIDENCE = 'NOT_ENOUGH_EVIDENCE';

    public const NOT_REPORTABLE = 'NOT_REPORTABLE';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::STRONG_CASE, self::POSSIBLE_CASE, self::NOT_ENOUGH_EVIDENCE, self::NOT_REPORTABLE];
    }

    public static function label(string $verdict): string
    {
        return match ($verdict) {
            self::STRONG_CASE => __('Credible case'),
            self::POSSIBLE_CASE => __('Possible case'),
            self::NOT_ENOUGH_EVIDENCE => __('Not enough evidence'),
            default => __('Not reportable'),
        };
    }

    public static function normalize(?string $verdict): string
    {
        $candidate = strtoupper(trim((string) $verdict));
        $candidate = str_replace([' ', '-'], '_', $candidate);

        return in_array($candidate, self::all(), true) ? $candidate : self::NOT_ENOUGH_EVIDENCE;
    }

    /**
     * The status the current Reportable Reviews pipeline would show for this
     * verdict, so the shadow benchmark can compare apples with apples.
     */
    public static function currentPipelineStatus(string $verdict): string
    {
        return match ($verdict) {
            self::STRONG_CASE => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            self::POSSIBLE_CASE => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            self::NOT_ENOUGH_EVIDENCE => ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            default => ReviewReportabilityStatus::NOT_REPORTABLE,
        };
    }
}
