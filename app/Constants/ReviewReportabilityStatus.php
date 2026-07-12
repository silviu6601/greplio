<?php

namespace App\Constants;

class ReviewReportabilityStatus
{
    public const NOT_CHECKED = 'not_checked';

    public const LIKELY_REPORTABLE = 'likely_reportable';

    public const POSSIBLY_REPORTABLE = 'possibly_reportable';

    public const INSUFFICIENT_EVIDENCE = 'insufficient_evidence';

    public const UNLIKELY_REPORTABLE = 'unlikely_reportable';

    public const NOT_REPORTABLE = 'not_reportable';

    public const NEEDS_HUMAN_REVIEW = 'needs_human_review';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::NOT_CHECKED => __('Not checked'),
            self::LIKELY_REPORTABLE => __('Report now'),
            self::POSSIBLY_REPORTABLE => __('Inspect before reporting'),
            self::INSUFFICIENT_EVIDENCE => __('Insufficient evidence'),
            self::UNLIKELY_REPORTABLE => __('Not reportable'),
            self::NOT_REPORTABLE => __('Not reportable'),
            self::NEEDS_HUMAN_REVIEW => __('Inspect'),
        ];
    }
}
