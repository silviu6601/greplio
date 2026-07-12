<?php

namespace App\Constants;

class ReviewReportSuccessChance
{
    public const HIGH = 'High';

    public const MEDIUM = 'Medium';

    public const LOW = 'Low';

    public const VERY_LOW = 'Very low';

    public const NONE = 'None';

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
}
