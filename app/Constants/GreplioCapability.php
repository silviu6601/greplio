<?php

namespace App\Constants;

/**
 * Canonical Greplio commercial capability keys (Step 18A).
 *
 * Stable identifiers used by the entitlement catalog. Internal services are
 * NOT all exposed as commercial features; only customer-meaningful bundles
 * belong here. Deployment gates, customer policy, and domain readiness stay
 * authoritative on top of these.
 */
class GreplioCapability
{
    public const CORE_REVIEWS = 'core_reviews';

    public const REVIEW_REPLY_AI = 'review_reply_ai';

    public const PROFILE_HEALTH = 'profile_health';

    public const GOOGLE_POSTS = 'google_posts';

    public const REVIEW_GROWTH = 'review_growth';

    public const CUSTOMER_DATA_INGESTION = 'customer_data_ingestion';

    public const OPERATIONS_MANAGER = 'operations_manager';

    public const LOCAL_VISIBILITY = 'local_visibility';

    public const COMPETITIVE_GROWTH = 'competitive_growth';

    public const MULTI_SOURCE_REPUTATION = 'multi_source_reputation';

    public const PORTFOLIO_AUTOPILOT = 'portfolio_autopilot';

    public const AUTONOMY = 'autonomy';

    public const HQ_INTELLIGENCE = 'hq_intelligence';

    public const OUTCOME_INTELLIGENCE = 'outcome_intelligence';

    public const LOCATION_GROUPS = 'location_groups';

    public const MONTHLY_REPORTS = 'monthly_reports';

    public const AGENCY_COMMAND_CENTER = 'agency_command_center';

    public const WHITE_LABEL_REPORTS = 'white_label_reports';

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::CORE_REVIEWS => 'Review Manager',
            self::REVIEW_REPLY_AI => 'AI reply drafts',
            self::PROFILE_HEALTH => 'Google profile health',
            self::GOOGLE_POSTS => 'Google posts',
            self::REVIEW_GROWTH => 'Review growth',
            self::CUSTOMER_DATA_INGESTION => 'Customer / visit data ingestion',
            self::OPERATIONS_MANAGER => 'Operations automation',
            self::LOCAL_VISIBILITY => 'Local visibility',
            self::COMPETITIVE_GROWTH => 'Competitive growth intelligence',
            self::MULTI_SOURCE_REPUTATION => 'Multi-source reputation',
            self::PORTFOLIO_AUTOPILOT => 'Portfolio autopilot',
            self::AUTONOMY => 'Autonomy',
            self::HQ_INTELLIGENCE => 'HQ intelligence',
            self::OUTCOME_INTELLIGENCE => 'Business outcome intelligence',
            self::LOCATION_GROUPS => 'Location groups',
            self::MONTHLY_REPORTS => 'Monthly executive reports',
            self::AGENCY_COMMAND_CENTER => 'Agency command center',
            self::WHITE_LABEL_REPORTS => 'White-label reports',
        ];
    }
}
