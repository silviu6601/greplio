<?php

namespace App\Constants;

/**
 * Step 42 — stable keys for the orchestrated specialist managers.
 */
class ManagerComponentKey
{
    public const REVIEWS = 'reviews';

    public const REVIEW_REPLIES = 'review_replies';

    public const CUSTOMER_ISSUES = 'customer_issues';

    public const REPORTABLE_REVIEWS = 'reportable_reviews';

    public const REVIEW_GROWTH = 'review_growth';

    public const REVIEW_TRAINING = 'review_training';

    public const PROFILE_HEALTH = 'profile_health';

    public const LOCAL_SEO_HEALTH = 'local_seo_health';

    public const LOCAL_VISIBILITY = 'local_visibility';

    public const CONTENT_IDEAS = 'content_ideas';

    public const GOOGLE_POSTS = 'google_posts';

    public const REPORTS = 'reports';

    public const ALL = [
        self::REVIEWS,
        self::REVIEW_REPLIES,
        self::CUSTOMER_ISSUES,
        self::REPORTABLE_REVIEWS,
        self::REVIEW_GROWTH,
        self::REVIEW_TRAINING,
        self::PROFILE_HEALTH,
        self::LOCAL_SEO_HEALTH,
        self::LOCAL_VISIBILITY,
        self::CONTENT_IDEAS,
        self::GOOGLE_POSTS,
        self::REPORTS,
    ];
}
