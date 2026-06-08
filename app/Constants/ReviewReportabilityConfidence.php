<?php

namespace App\Constants;

class ReviewReportabilityConfidence
{
    public const LOW = 'low';

    public const MEDIUM = 'medium';

    public const HIGH = 'high';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::LOW => __('Low'),
            self::MEDIUM => __('Medium'),
            self::HIGH => __('High'),
        ];
    }
}
