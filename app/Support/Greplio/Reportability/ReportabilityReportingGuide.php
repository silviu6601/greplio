<?php

namespace App\Support\Greplio\Reportability;

use App\Constants\ReportabilityPolicyCategory;

/**
 * Step 27B.2 — how a manager actually acts on a reportability case.
 *
 * Greplio never submits a report to Google: this copy explains the manual
 * Google flow, what happens afterwards and where the official follow-up lives.
 * The policy wording and the official URLs come from the structured Google
 * policy taxonomy, so no view hardcodes them.
 */
class ReportabilityReportingGuide
{
    /**
     * The verdict keys where reporting a review is the relevant human next step.
     */
    public const REPORTABLE_VERDICT_KEYS = ['strong', 'possible'];

    public static function reportingIsRelevant(?string $verdictKey): bool
    {
        return in_array((string) $verdictKey, self::REPORTABLE_VERDICT_KEYS, true);
    }

    /**
     * The manual reporting steps. Google's own wording changes over time, so the
     * steps stay generic and never claim an exact Google label.
     *
     * @return array<int, string>
     */
    public static function steps(): array
    {
        return [
            __('Open the review in Google.'),
            __('Choose Google\'s report or flag review action.'),
            __('Select the reporting reason that best matches the policy Greplio identified.'),
            __('Submit the report in Google.'),
            __('Return to Greplio and mark the case as reported.'),
        ];
    }

    /**
     * The plain-English pointer from Greplio's canonical policy category to the
     * Google reporting reason that matches it.
     */
    public static function policyHint(?string $category): string
    {
        return match (ReportabilityPolicyCategory::validValue($category)) {
            ReportabilityPolicyCategory::PERSONAL_INFORMATION => __('Choose the closest Google reporting reason related to personal information or privacy.'),
            ReportabilityPolicyCategory::UNCLEAR_CONTENT => __('Choose the closest Google reporting reason related to content that is unclear or hard to understand.'),
            ReportabilityPolicyCategory::FAKE_ENGAGEMENT => __('Choose the closest Google reporting reason related to fake or incentivised engagement.'),
            ReportabilityPolicyCategory::MISREPRESENTATION => __('Choose the closest Google reporting reason related to misleading or false content.'),
            ReportabilityPolicyCategory::HARASSMENT => __('Choose the closest Google reporting reason related to harassment.'),
            ReportabilityPolicyCategory::HATE_SPEECH => __('Choose the closest Google reporting reason related to hate speech.'),
            ReportabilityPolicyCategory::OFFENSIVE_CONTENT => __('Choose the closest Google reporting reason related to offensive content.'),
            ReportabilityPolicyCategory::OBSCENITY_AND_PROFANITY => __('Choose the closest Google reporting reason related to obscenity or profanity.'),
            ReportabilityPolicyCategory::OFF_TOPIC => __('Choose the closest Google reporting reason related to off-topic content.'),
            ReportabilityPolicyCategory::ADVERTISING_AND_SOLICITATION => __('Choose the closest Google reporting reason related to advertising or solicitation.'),
            ReportabilityPolicyCategory::REPETITIVE_CONTENT => __('Choose the closest Google reporting reason related to repetitive content.'),
            default => __('Choose the Google reporting reason that best matches the policy above.'),
        };
    }

    public static function whatHappensNext(): string
    {
        return __('Google reviews the report and decides whether the review violates its policy. This can take several days.');
    }

    public static function appealNote(): string
    {
        return __('If Google finds no violation, you may be able to submit a one-time appeal through Google\'s Reviews Management Tool.');
    }

    public static function managementToolLabel(): string
    {
        return __('Google\'s Reviews Management Tool');
    }

    public static function appealLabel(): string
    {
        return __('Google\'s appeal guidance');
    }

    /**
     * @return array<int, string>
     */
    public static function bottomSteps(): array
    {
        return [
            __('Greplio finds a possible policy issue.'),
            __('You review the evidence.'),
            __('You report the review directly in Google.'),
            __('Mark it as reported in Greplio and track the result.'),
        ];
    }

    public static function truthStatement(): string
    {
        return __('A low rating or negative review is not automatically reportable. Google only removes reviews that violate its policies.');
    }

    public static function managementToolUrl(): string
    {
        return ReportabilityPolicyCategory::REVIEWS_MANAGEMENT_TOOL_URL;
    }

    public static function appealUrl(): string
    {
        return ReportabilityPolicyCategory::APPEAL_HELP_URL;
    }
}
