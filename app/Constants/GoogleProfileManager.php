<?php

namespace App\Constants;

/**
 * Step 28A — the bounded vocabulary of Google Profile Manager Intelligence.
 *
 * The AI proposes a prioritized plan; it may never invent a state, a priority
 * or a capability outside this list, and deterministic code enforces the
 * capability against what Greplio can actually do.
 */
class GoogleProfileManager
{
    public const STATE_FIX_FIRST = 'FIX_FIRST';

    public const STATE_IMPROVE = 'IMPROVE';

    public const STATE_UP_TO_DATE = 'UP_TO_DATE';

    public const PRIORITY_FIX_FIRST = 'FIX_FIRST';

    public const PRIORITY_IMPROVE = 'IMPROVE';

    public const PRIORITY_KEEP_FRESH = 'KEEP_FRESH';

    public const CAPABILITY_GREPLIO_CAN_DO = 'GREPLIO_CAN_DO';

    public const CAPABILITY_OPEN_GOOGLE = 'OPEN_GOOGLE';

    public const CAPABILITY_NEEDS_CUSTOMER_INFO = 'NEEDS_CUSTOMER_INFO';

    /**
     * @return array<int, string>
     */
    public static function states(): array
    {
        return [self::STATE_FIX_FIRST, self::STATE_IMPROVE, self::STATE_UP_TO_DATE];
    }

    /**
     * @return array<int, string>
     */
    public static function priorities(): array
    {
        return [self::PRIORITY_FIX_FIRST, self::PRIORITY_IMPROVE, self::PRIORITY_KEEP_FRESH];
    }

    /**
     * @return array<int, string>
     */
    public static function capabilities(): array
    {
        return [
            self::CAPABILITY_GREPLIO_CAN_DO,
            self::CAPABILITY_OPEN_GOOGLE,
            self::CAPABILITY_NEEDS_CUSTOMER_INFO,
        ];
    }
}
