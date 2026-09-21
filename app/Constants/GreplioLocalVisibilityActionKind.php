<?php

namespace App\Constants;

/**
 * Step 31C — who owns a Local Visibility next step.
 *
 * Measurement maintenance is Greplio's job. Those work items are
 * SYSTEM_ACTIONs and are never assigned to the business owner. Only a
 * CUSTOMER_BUSINESS_ACTION may surface as a customer task or a footer call to
 * action.
 */
class GreplioLocalVisibilityActionKind
{
    public const SYSTEM_ACTION = 'SYSTEM_ACTION';

    public const CUSTOMER_BUSINESS_ACTION = 'CUSTOMER_BUSINESS_ACTION';

    /**
     * Step 31C.1 — there is nothing for anyone to do right now. This is the
     * customer-facing state; system maintenance never takes its place.
     */
    public const MONITORING = 'MONITORING';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::SYSTEM_ACTION => __('Work Greplio does itself'),
            self::CUSTOMER_BUSINESS_ACTION => __('Work the business owner reviews'),
            self::MONITORING => __('Nothing to do right now'),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::SYSTEM_ACTION,
            self::CUSTOMER_BUSINESS_ACTION,
            self::MONITORING,
        ];
    }
}
