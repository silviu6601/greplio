<?php

namespace App\Constants;

/**
 * Deterministic go-live readiness states (Step 12A). No opaque score.
 */
class GreplioReadinessState
{
    public const READY = 'ready';

    public const ACTION_REQUIRED = 'action_required';

    public const OPTIONAL = 'optional';

    public const NOT_CONFIGURED = 'not_configured';

    public const BLOCKED = 'blocked';

    public const INSUFFICIENT_DATA = 'insufficient_data';

    public const NOT_APPLICABLE = 'not_applicable';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::READY => __('Ready'),
            self::ACTION_REQUIRED => __('Action required'),
            self::OPTIONAL => __('Optional'),
            self::NOT_CONFIGURED => __('Not configured'),
            self::BLOCKED => __('Blocked'),
            self::INSUFFICIENT_DATA => __('Insufficient data'),
            self::NOT_APPLICABLE => __('Not applicable'),
        ];
    }
}
