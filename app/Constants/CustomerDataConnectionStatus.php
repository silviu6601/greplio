<?php

namespace App\Constants;

class CustomerDataConnectionStatus
{
    public const ACTIVE = 'active';

    public const REVOKED = 'revoked';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::ACTIVE => __('Active'),
            self::REVOKED => __('Revoked'),
        ];
    }
}
