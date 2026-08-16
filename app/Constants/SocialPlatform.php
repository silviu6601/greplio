<?php

namespace App\Constants;

class SocialPlatform
{
    public const GOOGLE_BUSINESS = 'GOOGLE_BUSINESS';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::GOOGLE_BUSINESS,
        ];
    }
}
