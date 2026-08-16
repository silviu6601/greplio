<?php

namespace App\Constants;

class SocialPlatform
{
    public const FACEBOOK = 'FACEBOOK';

    public const GOOGLE_BUSINESS = 'GOOGLE_BUSINESS';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::FACEBOOK,
            self::GOOGLE_BUSINESS,
        ];
    }
}
