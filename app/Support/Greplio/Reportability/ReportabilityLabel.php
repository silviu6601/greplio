<?php

namespace App\Support\Greplio\Reportability;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityVerdict;

/**
 * Step 27A — plain business language for the reportability verdicts, actions
 * and the bounded policy taxonomy. Internal codes never reach the customer UI.
 */
class ReportabilityLabel
{
    public static function verdict(?string $verdict): string
    {
        return ReportabilityVerdict::label(ReportabilityVerdict::normalize($verdict));
    }

    public static function action(?string $action): string
    {
        return ReportabilityAction::label(ReportabilityAction::normalize($action));
    }

    public static function category(?string $category): string
    {
        if ($category === null || $category === '') {
            return __('No policy category');
        }

        return (string) (GoogleReviewReportCategory::options()[$category] ?? $category);
    }

    public static function categoryDescription(?string $category): ?string
    {
        if ($category === null || $category === '') {
            return null;
        }

        return GoogleReviewReportCategory::descriptions()[$category] ?? null;
    }
}
