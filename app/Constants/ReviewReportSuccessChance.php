<?php

namespace App\Constants;

class ReviewReportSuccessChance
{
    public const HIGH = 'High';

    public const MEDIUM = 'Medium';

    public const LOW = 'Low';

    public const VERY_LOW = 'Very low';

    public const NONE = 'None';

    /**
     * Customer-facing labels — NONE is never shown to customers.
     */
    public const CUSTOMER_LABELS = [
        self::HIGH => 'High',
        self::MEDIUM => 'Medium',
        self::LOW => 'Low',
        self::VERY_LOW => 'Very low',
    ];

    /** Score floor for each chance tier. */
    public const SCORE_FLOOR = [
        self::HIGH => 76,
        self::MEDIUM => 51,
        self::LOW => 26,
        self::VERY_LOW => 1,
    ];

    /** Score ceiling for each chance tier. */
    public const SCORE_CEILING = [
        self::HIGH => 100,
        self::MEDIUM => 75,
        self::LOW => 50,
        self::VERY_LOW => 25,
    ];

    /** Customer-facing recommendation text. */
    public const RECOMMENDATION = [
        self::HIGH => 'Report now',
        self::MEDIUM => 'Inspect before reporting',
        self::LOW => 'Possible — inspect first',
        self::VERY_LOW => 'Unlikely — public reply recommended',
    ];

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::HIGH => __('High'),
            self::MEDIUM => __('Medium'),
            self::LOW => __('Low'),
            self::VERY_LOW => __('Very low'),
            self::NONE => __('None'),
        ];
    }

    /**
     * Customer-facing label — never returns None.
     */
    public static function customerLabel(string $internalChance): string
    {
        if ($internalChance === self::NONE) {
            return self::CUSTOMER_LABELS[self::VERY_LOW];
        }

        return self::CUSTOMER_LABELS[$internalChance] ?? self::CUSTOMER_LABELS[self::VERY_LOW];
    }

    /**
     * Customer-facing score (1–100).
     */
    public static function customerScore(string $internalChance, int $confidenceScore = 0): int
    {
        if ($internalChance === self::NONE) {
            return self::SCORE_FLOOR[self::VERY_LOW];
        }

        $floor = self::SCORE_FLOOR[$internalChance] ?? self::SCORE_FLOOR[self::VERY_LOW];
        $ceiling = self::SCORE_CEILING[$internalChance] ?? self::SCORE_CEILING[self::VERY_LOW];

        if ($confidenceScore > 0) {
            return max($floor, min($ceiling, $confidenceScore));
        }

        return $floor;
    }

    /**
     * Customer-facing recommendation.
     */
    public static function customerRecommendation(string $internalChance): string
    {
        if ($internalChance === self::NONE) {
            return self::RECOMMENDATION[self::VERY_LOW];
        }

        return self::RECOMMENDATION[$internalChance] ?? self::RECOMMENDATION[self::VERY_LOW];
    }
}
