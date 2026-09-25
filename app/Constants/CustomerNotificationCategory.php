<?php

namespace App\Constants;

/**
 * Step 37B — the customer-level notification contract.
 *
 * The event engine keeps its internal event types; customers choose what they
 * hear about. Every category maps to the canonical event families already used
 * by AlertNotificationPreferenceService::preferenceKeysFor(), so several
 * internal events describing the same thing can never become several customer
 * notifications or several customer toggles.
 */
class CustomerNotificationCategory
{
    public const NEEDS_APPROVAL = 'needs_approval';

    public const CUSTOMER_PROBLEMS = 'customer_problems';

    public const GOOGLE_PROFILE = 'google_profile';

    /**
     * Step 40A.2D — internal staff review reminders (the canonical
     * GreplioNotification::CATEGORY_REVIEW_GROWTH events surfaced to customers).
     */
    public const REVIEW_REMINDERS = 'review_reminders';

    public const OPERATIONS = 'operations';

    public const REPORTS = 'reports';

    public const CATEGORIES = [
        self::NEEDS_APPROVAL,
        self::CUSTOMER_PROBLEMS,
        self::GOOGLE_PROFILE,
        self::OPERATIONS,
        self::REPORTS,
        self::REVIEW_REMINDERS,
    ];

    /**
     * Category => the canonical event family keys it owns.
     *
     * @var array<string, array<int, string>>
     */
    public const EVENTS = [
        self::NEEDS_APPROVAL => [
            GreplioAlertType::REPLY_DRAFT_NEEDS_APPROVAL,
        ],
        self::CUSTOMER_PROBLEMS => [
            GreplioAlertType::NEW_REVIEW_DETECTED,
            GreplioAlertType::NEW_LOW_RATING_REVIEW,
            GreplioAlertType::NEGATIVE_REVIEW_DETECTED,
            GreplioAlertType::RISKY_REVIEW,
            GreplioAlertType::RISKY_REVIEW_DETECTED,
            GreplioAlertType::UNANSWERED_REVIEW,
            GreplioAlertType::UNANSWERED_REVIEW_THRESHOLD_EXCEEDED,
            GreplioAlertType::LOW_SCORE_DROP,
            GreplioAlertType::RATING_DROP_DETECTED,
            GreplioAlertType::LOW_AVERAGE_RATING,
            GreplioAlertType::LOCATION_SCORE_HIGH_RISK,
            GreplioAlertType::NO_NEW_REVIEWS_DETECTED,
            GreplioAlertType::NO_NEW_REVIEWS,
        ],
        self::GOOGLE_PROFILE => [
            GreplioAlertType::PROFILE_ISSUE,
            GreplioAlertType::PROFILE_MISSING_WEBSITE,
            GreplioAlertType::PROFILE_MISSING_PHONE,
            GreplioAlertType::PROFILE_MISSING_HOURS,
            GreplioAlertType::PROFILE_LOW_PHOTO_COUNT,
            GreplioAlertType::STALE_BUSINESS_PROFILE,
            GreplioAlertType::BUSINESS_PROFILE_CHANGED,
            GreplioAlertType::BUSINESS_PROFILE_SYNC_FAILED,
        ],
        self::OPERATIONS => [
            GreplioAlertType::REVIEW_SYNC_FAILED,
            GreplioAlertType::TASK_ASSIGNED,
            GreplioAlertType::TASK_OVERDUE,
            GreplioAlertType::TASK_ESCALATED,
        ],
        self::REPORTS => [
            GreplioAlertType::WEEKLY_REPORT,
            GreplioAlertType::MONTHLY_REPORT,
        ],
    ];

    /**
     * Internal events that describe one underlying customer event. Reused from
     * the preference engine so detection is untouched and only presentation and
     * preference ownership are normalized.
     *
     * @var array<string, array<int, string>>
     */
    public const DUPLICATE_EVENT_GROUPS = [
        'new_review' => [
            GreplioAlertType::NEW_REVIEW_DETECTED,
            GreplioAlertType::NEW_LOW_RATING_REVIEW,
            GreplioAlertType::NEGATIVE_REVIEW_DETECTED,
        ],
        'risky_review' => [
            GreplioAlertType::RISKY_REVIEW,
            GreplioAlertType::RISKY_REVIEW_DETECTED,
        ],
        'unanswered_review' => [
            GreplioAlertType::UNANSWERED_REVIEW,
            GreplioAlertType::UNANSWERED_REVIEW_THRESHOLD_EXCEEDED,
        ],
        'google_profile' => [
            GreplioAlertType::PROFILE_ISSUE,
            GreplioAlertType::PROFILE_MISSING_WEBSITE,
            GreplioAlertType::PROFILE_MISSING_PHONE,
            GreplioAlertType::PROFILE_MISSING_HOURS,
            GreplioAlertType::PROFILE_LOW_PHOTO_COUNT,
            GreplioAlertType::STALE_BUSINESS_PROFILE,
            GreplioAlertType::BUSINESS_PROFILE_CHANGED,
            GreplioAlertType::BUSINESS_PROFILE_SYNC_FAILED,
        ],
        'no_new_reviews' => [
            GreplioAlertType::NO_NEW_REVIEWS,
            GreplioAlertType::NO_NEW_REVIEWS_DETECTED,
        ],
        'score_drop' => [
            GreplioAlertType::LOW_SCORE_DROP,
            GreplioAlertType::RATING_DROP_DETECTED,
            GreplioAlertType::LOW_AVERAGE_RATING,
            GreplioAlertType::LOCATION_SCORE_HIGH_RISK,
        ],
        'report_ready' => [
            GreplioAlertType::WEEKLY_REPORT,
            GreplioAlertType::MONTHLY_REPORT,
        ],
    ];

    public static function label(string $category): string
    {
        return match ($category) {
            self::NEEDS_APPROVAL => __('Needs my approval'),
            self::CUSTOMER_PROBLEMS => __('Customer problems'),
            self::GOOGLE_PROFILE => __('Google profile'),
            self::OPERATIONS => __('Operations'),
            self::REPORTS => __('Reports'),
            self::REVIEW_REMINDERS => __('Review reminders'),
            default => __('Other'),
        };
    }

    public static function description(string $category): string
    {
        return match ($category) {
            self::NEEDS_APPROVAL => __('Something Greplio prepared is waiting for your review.'),
            self::CUSTOMER_PROBLEMS => __('Serious reviews and recurring complaints that need attention.'),
            self::GOOGLE_PROFILE => __('Your Google profile needs a decision or is missing something.'),
            self::OPERATIONS => __('Sync, delivery or task problems that genuinely need attention.'),
            self::REPORTS => __('Weekly and monthly reports are ready.'),
            self::REVIEW_REMINDERS => __('Internal reminders to your team to ask genuine customers for an honest review.'),
            default => '',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::CATEGORIES)
            ->mapWithKeys(fn (string $category): array => [$category => self::label($category)])
            ->all();
    }

    /**
     * The category that owns an internal event, if any. Events outside the
     * customer contract (for example manual "custom" rules) return null so they
     * stay out of the customer matrix.
     */
    public static function forEvent(string $eventType): ?string
    {
        foreach (self::EVENTS as $category => $events) {
            if (in_array($eventType, $events, true)) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Plain-language name for a stored event. Raw slugs never reach the UI.
     */
    public static function eventLabel(string $eventType): string
    {
        return match ($eventType) {
            GreplioAlertType::NEW_REVIEW_DETECTED => __('New review'),
            GreplioAlertType::NEW_LOW_RATING_REVIEW => __('Low-rating review'),
            GreplioAlertType::NEGATIVE_REVIEW_DETECTED => __('Negative review'),
            GreplioAlertType::RISKY_REVIEW => __('Risky review'),
            GreplioAlertType::RISKY_REVIEW_DETECTED => __('Risky review detected'),
            GreplioAlertType::UNANSWERED_REVIEW => __('Unanswered review'),
            GreplioAlertType::UNANSWERED_REVIEW_THRESHOLD_EXCEEDED => __('Too many unanswered reviews'),
            GreplioAlertType::LOW_SCORE_DROP => __('Score dropped'),
            GreplioAlertType::RATING_DROP_DETECTED => __('Rating dropped'),
            GreplioAlertType::LOW_AVERAGE_RATING => __('Low average rating'),
            GreplioAlertType::LOCATION_SCORE_HIGH_RISK => __('Location score at risk'),
            GreplioAlertType::NO_NEW_REVIEWS => __('No new reviews'),
            GreplioAlertType::NO_NEW_REVIEWS_DETECTED => __('No new reviews detected'),
            GreplioAlertType::PROFILE_ISSUE => __('Google profile issue'),
            GreplioAlertType::PROFILE_MISSING_WEBSITE => __('Missing website on Google'),
            GreplioAlertType::PROFILE_MISSING_PHONE => __('Missing phone on Google'),
            GreplioAlertType::PROFILE_MISSING_HOURS => __('Missing hours on Google'),
            GreplioAlertType::PROFILE_LOW_PHOTO_COUNT => __('Few photos on Google'),
            GreplioAlertType::STALE_BUSINESS_PROFILE => __('Google profile data is stale'),
            GreplioAlertType::BUSINESS_PROFILE_CHANGED => __('Google profile changed'),
            GreplioAlertType::BUSINESS_PROFILE_SYNC_FAILED => __('Google profile sync failed'),
            GreplioAlertType::REPLY_DRAFT_NEEDS_APPROVAL => __('Reply ready for approval'),
            GreplioAlertType::REVIEW_SYNC_FAILED => __('Review sync failed'),
            GreplioAlertType::TASK_ASSIGNED => __('Staff task assigned'),
            GreplioAlertType::TASK_OVERDUE => __('Staff task overdue'),
            GreplioAlertType::TASK_ESCALATED => __('Staff task escalated'),
            GreplioAlertType::WEEKLY_REPORT => __('Weekly report'),
            GreplioAlertType::MONTHLY_REPORT => __('Monthly report'),
            GreplioAlertType::CUSTOM => __('Custom rule'),
            default => __('Notification rule'),
        };
    }

    /**
     * @return array<int, string>
     */
    public static function eventsFor(string $category): array
    {
        return self::EVENTS[$category] ?? [];
    }

    /**
     * Bridge from the notification engine's internal category names to the one
     * customer contract. Every surface (workspace matrix, member overrides,
     * mobile settings, recommended defaults) resolves categories through this
     * map, so a category can never appear twice or go missing.
     *
     * @var array<string, string>
     */
    public const NOTIFICATION_CATEGORY_MAP = [
        GreplioNotification::CATEGORY_REPUTATION_RISK => self::CUSTOMER_PROBLEMS,
        GreplioNotification::CATEGORY_HUMAN_APPROVAL => self::NEEDS_APPROVAL,
        GreplioNotification::CATEGORY_OPERATIONS => self::OPERATIONS,
        GreplioNotification::CATEGORY_REPORTS => self::REPORTS,
        GreplioNotification::CATEGORY_CONNECTION_SETUP => self::GOOGLE_PROFILE,
        GreplioNotification::CATEGORY_SYSTEM_ACCOUNT => self::OPERATIONS,
        GreplioNotification::CATEGORY_REVIEW_GROWTH => self::REVIEW_REMINDERS,
    ];

    public static function forNotificationCategory(string $notificationCategory): ?string
    {
        return self::NOTIFICATION_CATEGORY_MAP[$notificationCategory] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public static function duplicateEventGroups(): array
    {
        return array_keys(self::DUPLICATE_EVENT_GROUPS);
    }
}
