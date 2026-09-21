<?php

namespace App\Constants;

/**
 * Step 31C — the customer lifecycle vocabulary for a local visibility
 * intervention. Internal SEO workflow codes never reach the customer.
 */
class GreplioLocalVisibilityLifecycle
{
    public const GREPLIO_MONITORING = 'GREPLIO_MONITORING';

    public const READY_FOR_YOU = 'READY_FOR_YOU';

    public const ACTION_IN_PROGRESS = 'ACTION_IN_PROGRESS';

    public const CHECKING_RESULTS = 'CHECKING_RESULTS';

    public const IMPROVED = 'IMPROVED';

    public const NO_CLEAR_CHANGE = 'NO_CLEAR_CHANGE';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::GREPLIO_MONITORING,
            self::READY_FOR_YOU,
            self::ACTION_IN_PROGRESS,
            self::CHECKING_RESULTS,
            self::IMPROVED,
            self::NO_CLEAR_CHANGE,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::GREPLIO_MONITORING => __('Greplio is monitoring'),
            self::READY_FOR_YOU => __('Ready for you to review'),
            self::ACTION_IN_PROGRESS => __('Action in progress'),
            self::CHECKING_RESULTS => __('Checking the results'),
            self::IMPROVED => __('Visibility changed after the action'),
            self::NO_CLEAR_CHANGE => __('No clear change yet'),
        ];
    }
}
