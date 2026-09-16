<?php

namespace App\Constants;

/**
 * Step 26A — small, bounded Customer Issue Intelligence taxonomy.
 *
 * A review may carry several codes; exactly one is the primary issue. The
 * taxonomy stays deliberately coarse so recurrence stays meaningful and the
 * engine cannot fragment issues into dozens of micro-categories.
 */
class CustomerIssueCode
{
    public const WAIT_TIME = 'WAIT_TIME';

    public const RESERVATION = 'RESERVATION';

    public const BILLING = 'BILLING';

    public const STAFF_BEHAVIOR = 'STAFF_BEHAVIOR';

    public const FOOD_OR_PRODUCT = 'FOOD_OR_PRODUCT';

    public const CLEANLINESS = 'CLEANLINESS';

    public const PRICING = 'PRICING';

    public const NOISE_OR_ENVIRONMENT = 'NOISE_OR_ENVIRONMENT';

    public const SAFETY = 'SAFETY';

    public const DISCRIMINATION = 'DISCRIMINATION';

    public const PRIVACY = 'PRIVACY';

    public const ACCESSIBILITY = 'ACCESSIBILITY';

    public const OTHER = 'OTHER';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            self::WAIT_TIME,
            self::RESERVATION,
            self::BILLING,
            self::STAFF_BEHAVIOR,
            self::FOOD_OR_PRODUCT,
            self::CLEANLINESS,
            self::PRICING,
            self::NOISE_OR_ENVIRONMENT,
            self::SAFETY,
            self::DISCRIMINATION,
            self::PRIVACY,
            self::ACCESSIBILITY,
            self::OTHER,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::WAIT_TIME => __('Wait time'),
            self::RESERVATION => __('Reservation'),
            self::BILLING => __('Billing'),
            self::STAFF_BEHAVIOR => __('Staff behaviour'),
            self::FOOD_OR_PRODUCT => __('Food or product'),
            self::CLEANLINESS => __('Cleanliness'),
            self::PRICING => __('Pricing'),
            self::NOISE_OR_ENVIRONMENT => __('Noise or environment'),
            self::SAFETY => __('Safety'),
            self::DISCRIMINATION => __('Discrimination'),
            self::PRIVACY => __('Privacy'),
            self::ACCESSIBILITY => __('Accessibility'),
            self::OTHER => __('Other'),
        ];
    }

    /**
     * Customer-facing recurrence wording, e.g. "4 wait-time complaints".
     *
     * Count-aware so a single occurrence reads naturally
     * ("1 wait-time complaint", never "1 wait-time complaints").
     */
    public static function recurrenceNoun(string $code, int $count = 2): string
    {
        $singular = $count === 1;

        return match ($code) {
            self::WAIT_TIME => $singular ? __('wait-time complaint') : __('wait-time complaints'),
            self::RESERVATION => $singular ? __('reservation problem') : __('reservation problems'),
            self::BILLING => $singular ? __('billing complaint') : __('billing complaints'),
            self::STAFF_BEHAVIOR => $singular ? __('staff complaint') : __('staff complaints'),
            self::FOOD_OR_PRODUCT => $singular ? __('food or product complaint') : __('food or product complaints'),
            self::CLEANLINESS => $singular ? __('cleanliness complaint') : __('cleanliness complaints'),
            self::PRICING => $singular ? __('pricing complaint') : __('pricing complaints'),
            self::NOISE_OR_ENVIRONMENT => $singular ? __('noise or environment complaint') : __('noise or environment complaints'),
            self::SAFETY => $singular ? __('safety complaint') : __('safety complaints'),
            self::DISCRIMINATION => $singular ? __('discrimination complaint') : __('discrimination complaints'),
            self::PRIVACY => $singular ? __('privacy complaint') : __('privacy complaints'),
            self::ACCESSIBILITY => $singular ? __('accessibility complaint') : __('accessibility complaints'),
            default => $singular ? __('repeated complaint') : __('repeated complaints'),
        };
    }

    public static function isKnown(?string $code): bool
    {
        return is_string($code) && in_array($code, self::all(), true);
    }
}
