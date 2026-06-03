<?php

namespace App\Constants;

class BrandVoiceResponseLength
{
    public const SHORT = 'short';

    public const MEDIUM = 'medium';

    public const LONG = 'long';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::SHORT => __('Short'),
            self::MEDIUM => __('Medium'),
            self::LONG => __('Long'),
        ];
    }
}
