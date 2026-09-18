<?php

namespace App\Support\Greplio\ProfileManager;

use App\Constants\GoogleProfileManager;

/**
 * Step 28A — deterministic rules around the AI plan.
 *
 * The model proposes an ordered plan, but Greplio decides what it can actually
 * perform: an action is only GREPLIO_CAN_DO when an existing integration really
 * supports it. Grounded wording is enforced here too, so no ranking promise or
 * SEO myth can reach the customer.
 */
class GoogleProfileActionRules
{
    /**
     * Issue code → default action type. Unlisted codes fall back to the code.
     *
     * @var array<string, string>
     */
    public const CODES = [
        'missing_phone' => 'customer_edit_in_google',
        'missing_website' => 'customer_edit_in_google',
        'missing_hours' => 'customer_edit_in_google',
        'missing_special_hours' => 'customer_edit_in_google',
        'missing_description' => 'customer_edit_in_google',
        'missing_logo' => 'customer_edit_in_google',
        'missing_cover_photo' => 'customer_edit_in_google',
        'weak_photos' => 'customer_add_photos_in_google',
        'unclaimed_profile' => 'customer_claim_or_verify_in_google',
        'profile_data_conflict' => 'customer_confirm_in_google',
        'missing_primary_category' => 'customer_choose_category',
        'missing_services' => 'customer_provide_services',
        'missing_attributes' => 'customer_provide_attributes',
        'missing_booking_link' => 'customer_provide_booking_link',
        'no_google_posts' => 'greplio_publish_google_post',
        'stale_google_posts' => 'greplio_publish_google_post',
        'awaiting_review_reply' => 'greplio_review_reply_workflow',
    ];

    /**
     * @var array<int, string>
     */
    private const NEEDS_CUSTOMER_INFO_CODES = [
        'missing_primary_category',
        'missing_services',
        'missing_attributes',
        'missing_booking_link',
    ];

    /**
     * @var array<int, string>
     */
    /**
     * Work Greplio performs through an existing integration that requires a
     * verified Google Business destination.
     *
     * @var array<int, string>
     */
    private const GREPLIO_DESTINATION_CODES = [
        'no_google_posts',
        'stale_google_posts',
        'awaiting_review_reply',
    ];

    /**
     * Forbidden marketing phrasing: Greplio must never promise rankings,
     * removal, or guaranteed visibility.
     *
     * @var array<int, string>
     */
    public const RANKING_CLAIM_PATTERNS = [
        '/\bwill (rank|be ranked)\b/i',
        '/\brank(s|ed|ing)?\s+(higher|first|#?1|number one)\b/i',
        '/\bguarantee(d|s)?\b/i',
        '/\bboost (your )?(ranking|visibility|seo)\b/i',
        '/\bmove (you )?(up|higher) (in|on) (search|google|maps)\b/i',
        '/\bkeyword stuff(ing)?\b/i',
        '/\bbest (seo|ranking) (practice|trick)\b/i',
    ];

    public static function actionTypeFor(string $issueCode, ?string $proposed = null): string
    {
        if (is_string($proposed) && preg_match('/^[a-z0-9_]{3,60}$/', $proposed) === 1) {
            return $proposed;
        }

        return self::CODES[$issueCode] ?? 'customer_edit_in_google';
    }

    /**
     * The capability the customer actually sees. A GREPLIO_CAN_DO claim is only
     * allowed for work an existing Greplio integration really performs.
     */
    public static function capabilityFor(string $issueCode, array $facts): string
    {
        if (in_array($issueCode, self::GREPLIO_DESTINATION_CODES, true)) {
            return (bool) data_get($facts, 'capabilities.can_publish_google_post', false)
                ? GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO
                : GoogleProfileManager::CAPABILITY_OPEN_GOOGLE;
        }

        if (in_array($issueCode, self::NEEDS_CUSTOMER_INFO_CODES, true)) {
            return GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO;
        }

        return GoogleProfileManager::CAPABILITY_OPEN_GOOGLE;
    }

    public static function isKnownCode(string $issueCode): bool
    {
        return array_key_exists($issueCode, self::CODES);
    }

    /**
     * @return array<int, string>
     */
    public static function rankingClaims(string $text): array
    {
        $matches = [];

        foreach (self::RANKING_CLAIM_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $matches[] = $pattern;
            }
        }

        return $matches;
    }

    public static function sectionFor(string $issueCode): ?string
    {
        return match ($issueCode) {
            'missing_phone', 'missing_website', 'missing_booking_link' => 'contact_and_location',
            'missing_hours', 'missing_special_hours' => 'hours_and_special_hours',
            'missing_primary_category' => 'categories',
            'missing_services', 'missing_attributes' => 'services_and_attributes',
            'missing_description' => 'business_description',
            'missing_logo', 'missing_cover_photo', 'weak_photos' => 'photos_and_logo',
            'no_google_posts', 'stale_google_posts' => 'posts_and_updates',
            'awaiting_review_reply' => 'reviews_and_replies',
            'unclaimed_profile' => 'verification_and_eligibility',
            'profile_data_conflict' => 'profile_completeness_accuracy',
            default => null,
        };
    }
}
