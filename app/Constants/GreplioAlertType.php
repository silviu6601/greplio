<?php

namespace App\Constants;

class GreplioAlertType
{
    public const NEW_REVIEW_DETECTED = 'new_review_detected';

    public const NEW_LOW_RATING_REVIEW = 'new_low_rating_review';

    public const RISKY_REVIEW = 'risky_review';

    public const RISKY_REVIEW_DETECTED = 'risky_review_detected';

    public const NEGATIVE_REVIEW_DETECTED = 'negative_review_detected';

    public const UNANSWERED_REVIEW = 'unanswered_review';

    public const UNANSWERED_REVIEW_THRESHOLD_EXCEEDED = 'unanswered_review_threshold_exceeded';

    public const REPLY_DRAFT_NEEDS_APPROVAL = 'reply_draft_needs_approval';

    public const REVIEW_SYNC_FAILED = 'review_sync_failed';

    public const BUSINESS_PROFILE_SYNC_FAILED = 'business_profile_sync_failed';

    public const BUSINESS_PROFILE_CHANGED = 'business_profile_changed';

    public const RATING_DROP_DETECTED = 'rating_drop_detected';

    public const LOW_AVERAGE_RATING = 'low_average_rating';

    public const PROFILE_MISSING_WEBSITE = 'profile_missing_website';

    public const PROFILE_MISSING_PHONE = 'profile_missing_phone';

    public const PROFILE_MISSING_HOURS = 'profile_missing_hours';

    public const PROFILE_LOW_PHOTO_COUNT = 'profile_low_photo_count';

    public const STALE_BUSINESS_PROFILE = 'stale_business_profile';

    public const LOCATION_SCORE_HIGH_RISK = 'location_score_high_risk';

    public const TASK_OVERDUE = 'task_overdue';

    public const TASK_ASSIGNED = 'task_assigned';

    public const TASK_ESCALATED = 'task_escalated';

    public const WEEKLY_REPORT = 'weekly_report';

    /**
     * Step 23A — the persisted executive monthly value review is ready for the
     * customer. Delivery reuses the canonical report notification routing and
     * preference semantics.
     */
    public const MONTHLY_REPORT = 'monthly_report';

    public const PROFILE_ISSUE = 'profile_issue';

    public const NO_NEW_REVIEWS_DETECTED = 'no_new_reviews_detected';

    public const NO_NEW_REVIEWS = 'no_new_reviews';

    public const LOW_SCORE_DROP = 'low_score_drop';

    public const CUSTOM = 'custom';

    public const TYPES = [
        self::NEW_REVIEW_DETECTED,
        self::NEW_LOW_RATING_REVIEW,
        self::RISKY_REVIEW,
        self::RISKY_REVIEW_DETECTED,
        self::NEGATIVE_REVIEW_DETECTED,
        self::UNANSWERED_REVIEW,
        self::UNANSWERED_REVIEW_THRESHOLD_EXCEEDED,
        self::REPLY_DRAFT_NEEDS_APPROVAL,
        self::REVIEW_SYNC_FAILED,
        self::BUSINESS_PROFILE_SYNC_FAILED,
        self::BUSINESS_PROFILE_CHANGED,
        self::RATING_DROP_DETECTED,
        self::LOW_AVERAGE_RATING,
        self::PROFILE_MISSING_WEBSITE,
        self::PROFILE_MISSING_PHONE,
        self::PROFILE_MISSING_HOURS,
        self::PROFILE_LOW_PHOTO_COUNT,
        self::STALE_BUSINESS_PROFILE,
        self::LOCATION_SCORE_HIGH_RISK,
        self::TASK_OVERDUE,
        self::TASK_ASSIGNED,
        self::TASK_ESCALATED,
        self::WEEKLY_REPORT,
        self::MONTHLY_REPORT,
        self::PROFILE_ISSUE,
        self::NO_NEW_REVIEWS_DETECTED,
        self::NO_NEW_REVIEWS,
        self::LOW_SCORE_DROP,
        self::CUSTOM,
    ];

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::TYPES)
            ->mapWithKeys(fn (string $type): array => [$type => __(str($type)->headline()->toString())])
            ->all();
    }
}
