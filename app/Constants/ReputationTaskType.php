<?php

namespace App\Constants;

class ReputationTaskType
{
    public const REPLY_TO_REVIEWS = 'reply_to_reviews';

    public const APPROVE_REPLY_DRAFTS = 'approve_reply_drafts';

    public const PRINT_REVIEW_QR_SIGN = 'print_review_qr_sign';

    public const UPLOAD_GOOGLE_PHOTOS = 'upload_google_photos';

    public const CONFIRM_BUSINESS_HOURS = 'confirm_business_hours';

    public const PUBLISH_GOOGLE_POST = 'publish_google_post';

    public const SEND_REVIEW_REQUESTS = 'send_review_requests';

    public const REVIEW_RISK_ALERTS = 'review_risk_alerts';

    public const INVESTIGATE_RECURRING_ISSUE = 'investigate_recurring_issue';

    /** Step 37B — Google profile completeness work owned by Profile Health. */
    public const UPDATE_GOOGLE_PROFILE = 'update_google_profile';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::REPLY_TO_REVIEWS => __('Reply to reviews'),
            self::APPROVE_REPLY_DRAFTS => __('Approve reply drafts'),
            self::PRINT_REVIEW_QR_SIGN => __('Print review QR sign'),
            self::UPLOAD_GOOGLE_PHOTOS => __('Google profile photos'),
            self::CONFIRM_BUSINESS_HOURS => __('Google profile'),
            self::UPDATE_GOOGLE_PROFILE => __('Google profile'),
            self::PUBLISH_GOOGLE_POST => __('Google Posts'),
            self::SEND_REVIEW_REQUESTS => __('Review requests'),
            self::REVIEW_RISK_ALERTS => __('Customer issues'),
            self::INVESTIGATE_RECURRING_ISSUE => __('Customer issues'),
        ];
    }
}
