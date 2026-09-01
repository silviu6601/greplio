<?php

namespace App\Constants;

/**
 * Named portfolio priority bands (Step 15A) — ordering, not a weighted score.
 * 1 is most actionable; 7 is monitor.
 */
class CompetitivePriorityBand
{
    public const SEVERE_DETERIORATION_ACTIONABLE = 'severe_deterioration_actionable';

    public const STRONG_NEAR_WEAK_MARKET = 'strong_near_weak_market';

    public const COMPETITOR_DOMINANCE_CONTROLLABLE = 'competitor_dominance_controllable';

    public const PROFILE_FOUNDATION = 'profile_foundation';

    public const REPUTATION_REVIEW_GAP = 'reputation_review_gap';

    public const CONTENT_OPPORTUNITY = 'content_opportunity';

    public const MONITOR = 'monitor';
}
