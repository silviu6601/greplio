<?php

namespace App\Constants;

/**
 * Deterministic market opportunity reason codes (Step 15A). One primary
 * reason per opportunity; no opaque competitive score.
 */
class CompetitiveGapType
{
    public const STRONG_NEAR_WEAK_MARKET = 'strong_near_weak_market';

    public const WEAK_NEAR_AND_MARKET = 'weak_near_and_market';

    public const MARKET_DECLINING = 'market_declining';

    public const COMPETITOR_DOMINANCE = 'competitor_dominance';

    public const REPUTATION_GAP = 'reputation_gap';

    public const REVIEW_VOLUME_GAP = 'review_volume_gap';

    public const CONTENT_FRESHNESS_GAP = 'content_freshness_gap';

    public const PROFILE_FOUNDATION_GAP = 'profile_foundation_gap';

    public const NO_OBVIOUS_CONTROLLABLE_GAP = 'no_obvious_controllable_gap';

    public const INSUFFICIENT_DATA = 'insufficient_data';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::STRONG_NEAR_WEAK_MARKET => __('Strong nearby, weak market'),
            self::WEAK_NEAR_AND_MARKET => __('Weak nearby and market'),
            self::MARKET_DECLINING => __('Market declining'),
            self::COMPETITOR_DOMINANCE => __('Competitor dominance'),
            self::REPUTATION_GAP => __('Reputation gap'),
            self::REVIEW_VOLUME_GAP => __('Review volume gap'),
            self::CONTENT_FRESHNESS_GAP => __('Content freshness gap'),
            self::PROFILE_FOUNDATION_GAP => __('Profile foundation gap'),
            self::NO_OBVIOUS_CONTROLLABLE_GAP => __('No obvious controllable gap'),
            self::INSUFFICIENT_DATA => __('Insufficient data'),
        ];
    }
}
