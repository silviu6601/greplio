<?php

namespace App\Constants;

/**
 * Step 31C.1 — what the customer is told about a location, in plain language.
 *
 * Internal action codes never appear here: system maintenance is secondary
 * context, and only a real business action produces ACTION_READY.
 */
class GreplioLocalVisibilityCustomerStatus
{
    public const ACTION_READY = 'ACTION_READY';

    public const MONITORING = 'MONITORING';

    public const GATHERING_DATA = 'GATHERING_DATA';

    public const CHECKING_RESULTS = 'CHECKING_RESULTS';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::ACTION_READY,
            self::MONITORING,
            self::GATHERING_DATA,
            self::CHECKING_RESULTS,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::ACTION_READY => __('Recommended next step'),
            self::MONITORING => __('Nothing to change yet'),
            self::GATHERING_DATA => __('Nothing to do right now'),
            self::CHECKING_RESULTS => __('Greplio is checking the results'),
        ];
    }
}
