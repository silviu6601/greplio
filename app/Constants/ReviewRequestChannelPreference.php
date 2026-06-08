<?php

namespace App\Constants;

class ReviewRequestChannelPreference
{
    public const EMAIL = 'email';

    public const SMS = 'sms';

    public const BOTH = 'both';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::EMAIL => __('Email'),
            self::SMS => __('SMS'),
            self::BOTH => __('Both'),
        ];
    }
}
