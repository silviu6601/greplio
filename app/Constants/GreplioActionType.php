<?php

namespace App\Constants;

/**
 * Canonical Greplio action taxonomy (Step 10A).
 *
 * One shared list used by autonomy policy, Trust Record, HQ, and NBA.
 * Managers never use duplicate per-manager strings.
 */
class GreplioActionType
{
    public const INTERNAL_ANALYSIS = 'internal_analysis';

    public const CONTENT_PREPARATION = 'content_preparation';

    public const GOOGLE_POST_PUBLICATION = 'google_post_publication';

    public const REVIEW_REPLY_PREPARATION = 'review_reply_preparation';

    public const REVIEW_REPLY_PUBLICATION = 'review_reply_publication';

    public const REVIEW_GROWTH_CAMPAIGN_PREPARATION = 'review_growth_campaign_preparation';

    public const REVIEW_GROWTH_CAMPAIGN_SEND = 'review_growth_campaign_send';

    public const INTERNAL_OPERATIONAL_TASK_CREATION = 'internal_operational_task_creation';

    public const PROFILE_SUGGESTION_PREPARATION = 'profile_suggestion_preparation';

    public const GBP_PROFILE_MUTATION = 'gbp_profile_mutation';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::INTERNAL_ANALYSIS => __('Internal analysis'),
            self::CONTENT_PREPARATION => __('Content preparation'),
            self::GOOGLE_POST_PUBLICATION => __('Google post publication'),
            self::REVIEW_REPLY_PREPARATION => __('Review reply preparation'),
            self::REVIEW_REPLY_PUBLICATION => __('Review reply publication'),
            self::REVIEW_GROWTH_CAMPAIGN_PREPARATION => __('Review growth campaign preparation'),
            self::REVIEW_GROWTH_CAMPAIGN_SEND => __('Review growth campaign send'),
            self::INTERNAL_OPERATIONAL_TASK_CREATION => __('Internal operational task creation'),
            self::PROFILE_SUGGESTION_PREPARATION => __('Profile suggestion preparation'),
            self::GBP_PROFILE_MUTATION => __('Google profile mutation'),
        ];
    }
}
