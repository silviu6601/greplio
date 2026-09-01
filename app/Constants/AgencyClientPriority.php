<?php

namespace App\Constants;

/**
 * Deterministic command-center priority classes (Step 16A). No opaque score.
 */
class AgencyClientPriority
{
    public const REPUTATION_RISK = 'reputation_risk';

    public const AUTOMATION_FAILURE = 'automation_failure';

    public const OPERATIONS_ATTENTION = 'operations_attention';

    public const HUMAN_ACTION_REQUIRED = 'human_action_required';

    public const SETUP_BLOCKED = 'setup_blocked';

    public const GROWTH_OPPORTUNITY = 'growth_opportunity';

    public const MANAGEMENT_ACTIVE = 'management_active';

    public const ORDER = [
        self::REPUTATION_RISK => 1,
        self::AUTOMATION_FAILURE => 2,
        self::OPERATIONS_ATTENTION => 3,
        self::HUMAN_ACTION_REQUIRED => 4,
        self::SETUP_BLOCKED => 5,
        self::GROWTH_OPPORTUNITY => 6,
        self::MANAGEMENT_ACTIVE => 7,
    ];
}
