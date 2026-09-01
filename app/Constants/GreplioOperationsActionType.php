<?php

namespace App\Constants;

/**
 * Deterministic issue → action mapping for recurring operational themes
 * (Step 11A). Every action has a concrete completion criterion — never a
 * vague "improve customer satisfaction".
 */
class GreplioOperationsActionType
{
    public const WAIT_TIME_INVESTIGATION = 'wait_time_investigation';

    public const CLEANLINESS_INSPECTION = 'cleanliness_inspection';

    public const STAFF_COACHING_PROCESS_CHECK = 'staff_coaching_process_check';

    public const SCHEDULING_REVIEW = 'scheduling_review';

    public const PRICING_COMMUNICATION_REVIEW = 'pricing_communication_review';

    public const QUALITY_MANAGER_REVIEW = 'quality_manager_review';

    public const GENERAL_OPERATIONAL_REVIEW = 'general_operational_review';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::WAIT_TIME_INVESTIGATION => __('Wait time investigation'),
            self::CLEANLINESS_INSPECTION => __('Cleanliness inspection'),
            self::STAFF_COACHING_PROCESS_CHECK => __('Staff coaching / process check'),
            self::SCHEDULING_REVIEW => __('Scheduling review'),
            self::PRICING_COMMUNICATION_REVIEW => __('Pricing / communication review'),
            self::QUALITY_MANAGER_REVIEW => __('Manager quality review'),
            self::GENERAL_OPERATIONAL_REVIEW => __('General operational review'),
        ];
    }
}
