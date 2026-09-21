<?php

namespace App\Constants;

/**
 * Step 31C — the single customer-value decision the Local Visibility Action
 * Manager may return for one location. Measurement maintenance is not a
 * customer decision (see GreplioLocalVisibilitySystemAction).
 */
class GreplioLocalVisibilityDecision
{
    public const NO_ACTION_MONITOR = 'NO_ACTION_MONITOR';

    public const PREPARE_CONTENT = 'PREPARE_CONTENT';

    public const FIX_PROFILE = 'FIX_PROFILE';

    public const START_REVIEW_GROWTH = 'START_REVIEW_GROWTH';

    public const CUSTOMER_INFO_REQUIRED = 'CUSTOMER_INFO_REQUIRED';

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::NO_ACTION_MONITOR,
            self::PREPARE_CONTENT,
            self::FIX_PROFILE,
            self::START_REVIEW_GROWTH,
            self::CUSTOMER_INFO_REQUIRED,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::NO_ACTION_MONITOR => __('No action needed right now'),
            self::PREPARE_CONTENT => __('Prepare content'),
            self::FIX_PROFILE => __('Fix Google profile'),
            self::START_REVIEW_GROWTH => __('Start review growth'),
            self::CUSTOMER_INFO_REQUIRED => __('Customer information needed'),
        ];
    }
}
