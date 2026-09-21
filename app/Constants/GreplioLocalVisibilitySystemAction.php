<?php

namespace App\Constants;

/**
 * Step 31C — measurement-maintenance work Greplio performs for the customer.
 *
 * Every value here is internal: it may be queued/executed inside the existing
 * bounded provider and cost rules, but it must never be presented as a task the
 * business owner has to do.
 */
class GreplioLocalVisibilitySystemAction
{
    public const REFRESH_MEASUREMENTS = 'REFRESH_MEASUREMENTS';

    public const REFRESH_ANALYSIS = 'REFRESH_ANALYSIS';

    public const REPLACE_BAD_TRACKED_SEARCH = 'REPLACE_BAD_TRACKED_SEARCH';

    public const ADD_MISSING_AREA_MEASUREMENT = 'ADD_MISSING_AREA_MEASUREMENT';

    public const WAIT_FOR_MORE_DATA = 'WAIT_FOR_MORE_DATA';

    public const MONITOR_NEXT_CYCLE = 'MONITOR_NEXT_CYCLE';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::REFRESH_MEASUREMENTS,
            self::REFRESH_ANALYSIS,
            self::REPLACE_BAD_TRACKED_SEARCH,
            self::ADD_MISSING_AREA_MEASUREMENT,
            self::WAIT_FOR_MORE_DATA,
            self::MONITOR_NEXT_CYCLE,
        ];
    }

    /**
     * Customer-safe wording for work Greplio performs itself.
     *
     * @return array<string, string>
     */
    public static function customerCopy(): array
    {
        return [
            self::REFRESH_MEASUREMENTS => __('Greplio is refreshing measurements for this location automatically.'),
            self::REFRESH_ANALYSIS => __('Greplio is updating this location\'s analysis automatically.'),
            self::REPLACE_BAD_TRACKED_SEARCH => __('Greplio replaced an invalid search and will measure the new one next week.'),
            self::ADD_MISSING_AREA_MEASUREMENT => __('Greplio is adding the missing wider-area measurement.'),
            self::WAIT_FOR_MORE_DATA => __('Greplio is gathering more data.'),
            self::MONITOR_NEXT_CYCLE => __('Greplio is monitoring this location each week.'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::REFRESH_MEASUREMENTS => __('Refresh measurements'),
            self::REFRESH_ANALYSIS => __('Refresh analysis'),
            self::REPLACE_BAD_TRACKED_SEARCH => __('Replace invalid tracked search'),
            self::ADD_MISSING_AREA_MEASUREMENT => __('Add missing area measurement'),
            self::WAIT_FOR_MORE_DATA => __('Wait for more data'),
            self::MONITOR_NEXT_CYCLE => __('Monitor next cycle'),
        ];
    }

    public static function customerMessage(string $action): string
    {
        return self::customerCopy()[$action] ?? __('Greplio is handling this automatically.');
    }
}
