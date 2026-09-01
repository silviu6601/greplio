<?php

namespace App\Constants;

/**
 * Explicit provider capability flags (Step 14A). Read-only sources may only
 * implement read capabilities; the UI never shows unsupported actions.
 */
class ReputationSourceCapability
{
    public const CAN_READ_REVIEWS = 'can_read_reviews';

    public const CAN_READ_RATING = 'can_read_rating';

    public const CAN_READ_TOTAL_REVIEW_COUNT = 'can_read_total_review_count';

    public const CAN_READ_OWNER_REPLY = 'can_read_owner_reply';

    public const CAN_INCREMENTALLY_SYNC = 'can_incrementally_sync';

    public const CAN_REPLY = 'can_reply';

    public const CAN_REPORT_REVIEW = 'can_report_review';

    public const CAN_PUBLISH_CONTENT = 'can_publish_content';
}
