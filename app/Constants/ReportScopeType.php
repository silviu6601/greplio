<?php

namespace App\Constants;

/**
 * Step 24H.4.1 — report schedule location scope.
 */
class ReportScopeType
{
    public const ALL = 'all';

    public const GROUP = 'group';

    public const LOCATION = 'location';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::ALL => __('All locations'),
            self::GROUP => __('A location group'),
            self::LOCATION => __('One location'),
        ];
    }
}
