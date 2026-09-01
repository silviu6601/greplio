<?php

namespace App\Constants;

/**
 * Canonical longitudinal signals (Step 17A). Derived from persisted data
 * only; absent history stays INSUFFICIENT_DATA.
 */
class GreplioOutcomeSignal
{
    public const REVIEW_VELOCITY = 'review_velocity';

    public const AVERAGE_RATING = 'average_rating';

    public const NEGATIVE_THEME = 'negative_theme';

    public const ISSUE_EVIDENCE = 'issue_evidence';

    public const ISSUE_RESOLUTION = 'issue_resolution';

    public const TASK_COMPLETION = 'task_completion';

    public const TASK_TIMELINESS = 'task_timeliness';

    public const CAMPAIGN_ACTIVITY = 'campaign_activity';

    public const POST_PUBLICATION = 'post_publication';

    public const VISIBILITY_POSITION = 'visibility_position';

    public const COMPETITIVE_MARKET_POSITION = 'competitive_market_position';
}
