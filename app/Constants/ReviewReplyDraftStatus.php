<?php

namespace App\Constants;

class ReviewReplyDraftStatus
{
    public const DRAFT = 'draft';

    public const PENDING_REVIEW = 'pending_review';

    public const NEEDS_APPROVAL = 'needs_approval';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const NEEDS_CHANGES = 'needs_changes';

    public const ARCHIVED = 'archived';
}
