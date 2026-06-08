<?php

namespace App\Constants;

class ReviewReportabilityEventType
{
    public const ANALYZED = 'analyzed';

    public const MARKED_MANUALLY_REPORTED = 'marked_manually_reported';

    public const STATUS_UPDATED = 'status_updated';

    public const NOTE_COPIED = 'note_copied';

    public const RESPONSE_COPIED = 'response_copied';
}
