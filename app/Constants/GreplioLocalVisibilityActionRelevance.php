<?php

namespace App\Constants;

/**
 * Step 31C.2 — whether a proposed business action is actually relevant to the
 * measured Local Visibility evidence.
 *
 * The Action Manager may propose an action; only a SUPPORTED action may become
 * the customer's next step.
 */
class GreplioLocalVisibilityActionRelevance
{
    public const SUPPORTED = 'SUPPORTED';

    public const WEAK_SUPPORT = 'WEAK_SUPPORT';

    public const UNSUPPORTED = 'UNSUPPORTED';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::SUPPORTED,
            self::WEAK_SUPPORT,
            self::UNSUPPORTED,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::SUPPORTED => __('Supported by the measured evidence'),
            self::WEAK_SUPPORT => __('Weakly supported'),
            self::UNSUPPORTED => __('Not supported by the measured evidence'),
        ];
    }
}
