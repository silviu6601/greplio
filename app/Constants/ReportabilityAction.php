<?php

namespace App\Constants;

/**
 * Step 27A — what the business should do next.
 *
 * REPORT is deliberately the rarest outcome: it means the supplied policy and
 * the review text give a credible basis for a Google report.
 */
class ReportabilityAction
{
    public const REPORT = 'REPORT';

    public const REVIEW_EVIDENCE = 'REVIEW_EVIDENCE';

    public const DO_NOT_REPORT = 'DO_NOT_REPORT';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::REPORT, self::REVIEW_EVIDENCE, self::DO_NOT_REPORT];
    }

    public static function label(string $action): string
    {
        return match ($action) {
            self::REPORT => __('Report to Google'),
            self::REVIEW_EVIDENCE => __('Check the evidence first'),
            default => __('Do not report'),
        };
    }

    public static function normalize(?string $action): string
    {
        $candidate = strtoupper(trim((string) $action));
        $candidate = str_replace([' ', '-'], '_', $candidate);

        return in_array($candidate, self::all(), true) ? $candidate : self::DO_NOT_REPORT;
    }

    /**
     * Conservative pairing when the model's action fights its verdict.
     */
    public static function forVerdict(string $verdict): string
    {
        return match ($verdict) {
            ReportabilityVerdict::STRONG_CASE => self::REPORT,
            ReportabilityVerdict::POSSIBLE_CASE => self::REVIEW_EVIDENCE,
            default => self::DO_NOT_REPORT,
        };
    }
}
