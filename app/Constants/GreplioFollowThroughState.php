<?php

namespace App\Constants;

/**
 * Workflow follow-through states (Step 17A). Execution facts only; never
 * staff quality or personality scoring.
 */
class GreplioFollowThroughState
{
    public const CONSISTENT_FOLLOW_THROUGH = 'consistent_follow_through';

    public const MIXED_FOLLOW_THROUGH = 'mixed_follow_through';

    public const NEEDS_ATTENTION = 'needs_attention';

    public const INSUFFICIENT_DATA = 'insufficient_data';
}
