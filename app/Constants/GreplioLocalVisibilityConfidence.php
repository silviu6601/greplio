<?php

namespace App\Constants;

/**
 * Step 31C — evidence strength for a Local Visibility decision.
 *
 * Deliberately categorical: Greplio never shows a numeric confidence score.
 */
class GreplioLocalVisibilityConfidence
{
    public const ENOUGH_EVIDENCE = 'ENOUGH_EVIDENCE';

    public const EARLY_SIGNAL = 'EARLY_SIGNAL';

    public const NOT_ENOUGH_DATA = 'NOT_ENOUGH_DATA';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::ENOUGH_EVIDENCE,
            self::EARLY_SIGNAL,
            self::NOT_ENOUGH_DATA,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::ENOUGH_EVIDENCE => __('Enough evidence'),
            self::EARLY_SIGNAL => __('Early signal'),
            self::NOT_ENOUGH_DATA => __('Not enough data yet'),
        ];
    }
}
