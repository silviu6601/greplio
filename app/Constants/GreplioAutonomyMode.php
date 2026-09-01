<?php

namespace App\Constants;

/**
 * Customer-facing autonomy levels (Step 10A).
 *
 * MANUAL_ONLY: Greplio may observe/analyze only.
 * AUTO_PREPARE: Greplio may prepare work automatically; execution stays human.
 * APPROVAL_REQUIRED: execution requires explicit human approval each time.
 * AUTO_EXECUTE_WITH_LIMITS: the customer pre-authorized execution within
 *   configured limits; this standing authorization replaces per-action
 *   approval but never compliance controls.
 * PAUSED: temporary customer pause for a tenant or location.
 */
class GreplioAutonomyMode
{
    public const MANUAL_ONLY = 'manual_only';

    public const AUTO_PREPARE = 'auto_prepare';

    public const APPROVAL_REQUIRED = 'approval_required';

    public const AUTO_EXECUTE_WITH_LIMITS = 'auto_execute_with_limits';

    public const PAUSED = 'paused';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::MANUAL_ONLY => __('Manual only'),
            self::AUTO_PREPARE => __('Prepare automatically'),
            self::APPROVAL_REQUIRED => __('Ask before every action'),
            self::AUTO_EXECUTE_WITH_LIMITS => __('Run automatically within my limits'),
            self::PAUSED => __('Paused'),
        ];
    }
}
