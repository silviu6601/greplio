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

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::REPLY_TO_REVIEWS => __('Reply to Reviews'),
            self::APPROVE_REPLY_DRAFTS => __('Approve Reply Drafts'),
            self::PRINT_REVIEW_QR_SIGN => __('Print Review QR Sign'),
            self::UPLOAD_GOOGLE_PHOTOS => __('Upload Google Photos'),
            self::CONFIRM_BUSINESS_HOURS => __('Confirm Business Hours'),
            self::PUBLISH_GOOGLE_POST => __('Publish Google Post'),
            self::SEND_REVIEW_REQUESTS => __('Send Review Requests'),
            self::REVIEW_RISK_ALERTS => __('Review Risk Alerts'),
        ];
    }
}
