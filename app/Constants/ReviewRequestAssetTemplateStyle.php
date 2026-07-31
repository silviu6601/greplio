<?php

namespace App\Constants;

class ReviewRequestAssetTemplateStyle
{
    public const PREMIUM_CENTERED = 'premium_centered';

    public const MINIMAL_CLEAN = 'minimal_clean';

    public const GOOGLE_REVIEW_TEXT = 'google_review_text';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::PREMIUM_CENTERED => __('Premium Centered'),
            self::MINIMAL_CLEAN => __('Minimal Clean'),
            self::GOOGLE_REVIEW_TEXT => __('Google Review Text Badge'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function orientations(): array
    {
        return [
            'portrait' => __('Portrait'),
            'landscape' => __('Landscape'),
        ];
    }
}
