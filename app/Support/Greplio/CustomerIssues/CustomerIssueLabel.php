<?php

namespace App\Support\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;

/**
 * Step 26B — plain business language for the internal issue taxonomy.
 *
 * Enums are an implementation detail: a manager reads "Long wait", never
 * WAIT_TIME, and never sees provider, model or rule-source wording.
 */
class CustomerIssueLabel
{
    public static function for(?string $code): string
    {
        return match ($code) {
            CustomerIssueCode::WAIT_TIME => __('Long wait'),
            CustomerIssueCode::STAFF_BEHAVIOR => __('Staff/service concern'),
            CustomerIssueCode::BILLING => __('Billing issue'),
            CustomerIssueCode::RESERVATION => __('Reservation issue'),
            CustomerIssueCode::FOOD_OR_PRODUCT => __('Food/product issue'),
            CustomerIssueCode::CLEANLINESS => __('Cleanliness concern'),
            CustomerIssueCode::PRICING => __('Pricing concern'),
            CustomerIssueCode::NOISE_OR_ENVIRONMENT => __('Noise or environment'),
            CustomerIssueCode::SAFETY => __('Safety concern'),
            CustomerIssueCode::DISCRIMINATION => __('Discrimination concern'),
            CustomerIssueCode::PRIVACY => __('Privacy concern'),
            CustomerIssueCode::ACCESSIBILITY => __('Accessibility concern'),
            CustomerIssueCode::OTHER => __('Other concern'),
            default => __('Customer issue'),
        };
    }

    /**
     * Reverse lookup so searching a plain-language label finds the issue code.
     *
     * @return array<int, string>
     */
    public static function codesMatching(string $search): array
    {
        $needle = mb_strtolower(trim($search));

        if ($needle === '') {
            return [];
        }

        $matches = [];

        foreach (CustomerIssueCode::all() as $code) {
            if ($code === CustomerIssueCode::NO_SPECIFIC_ISSUE) {
                continue;
            }

            $label = mb_strtolower(self::for($code));

            if (str_contains($label, $needle) || str_contains($needle, $label)) {
                $matches[] = $code;
            }
        }

        return $matches;
    }
}
