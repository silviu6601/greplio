<?php

namespace App\Constants;

/**
 * Bounded management learning patterns (Step 17A). Deterministic; no AI
 * selects patterns; no black box.
 */
class ManagementLearningPatternType
{
    public const REPEATED_SUCCESSFUL_ASSOCIATION = 'repeated_successful_association';

    public const REPEATED_NO_CHANGE = 'repeated_no_change';

    public const RELAPSE_PATTERN = 'relapse_pattern';

    public const EXECUTION_BOTTLENECK = 'execution_bottleneck';

    public const PERSISTENT_ISSUE = 'persistent_issue';

    public const REPEATED_ACTION_NO_CLEAR_IMPROVEMENT = 'repeated_action_no_clear_improvement';

    public const COMPARABLE_LOCATION_OUTLIER = 'comparable_location_outlier';

    public const INSUFFICIENT_DATA = 'insufficient_data';
}
