<?php

namespace App\Constants;

class ReportLocationScope
{
    public const ALL = 'all';

    public const SINGLE = 'single';

    public const SELECTED = 'selected';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::ALL => __('All Locations'),
            self::SINGLE => __('One Location'),
            self::SELECTED => __('Selected Locations'),
        ];
    }
}
