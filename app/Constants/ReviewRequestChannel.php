<?php

namespace App\Constants;

class ReviewRequestChannel
{
    public const EMAIL = 'email';

    public const SMS = 'sms';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::EMAIL => __('Email'),
            self::SMS => __('SMS'),
        ];
    }
}
