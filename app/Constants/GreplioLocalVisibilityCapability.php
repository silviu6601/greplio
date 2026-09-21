<?php

namespace App\Constants;

/**
 * Step 31C — what Greplio can actually do about a decision.
 */
class GreplioLocalVisibilityCapability
{
    public const GREPLIO_CAN_PREPARE = 'GREPLIO_CAN_PREPARE';

    public const GREPLIO_ALREADY_HANDLING = 'GREPLIO_ALREADY_HANDLING';

    public const NEEDS_CUSTOMER = 'NEEDS_CUSTOMER';

    public const NO_ACTION = 'NO_ACTION';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::GREPLIO_CAN_PREPARE,
            self::GREPLIO_ALREADY_HANDLING,
            self::NEEDS_CUSTOMER,
            self::NO_ACTION,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function customerCopy(): array
    {
        return [
            self::GREPLIO_CAN_PREPARE => __('Greplio prepared this'),
            self::GREPLIO_ALREADY_HANDLING => __('Greplio is already handling this'),
            self::NEEDS_CUSTOMER => __('You need to review this'),
            self::NO_ACTION => __('Nothing to do right now'),
        ];
    }
}
