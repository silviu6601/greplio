<?php

namespace App\Constants;

class ReviewReplyDraftEventType
{
    public const DRAFT_CREATED = 'draft_created';

    public const DRAFT_REGENERATED = 'draft_regenerated';

    public const DRAFT_APPROVED = 'draft_approved';

    public const DRAFT_REJECTED = 'draft_rejected';

    public const DRAFT_NEEDS_CHANGES = 'draft_needs_changes';

    public const DRAFT_EDITED = 'draft_edited';

    public const READY_TO_PUBLISH = 'ready_to_publish';

    public const PUBLISH_BLOCKED = 'publish_blocked';

    public const PUBLISH_UNMARKED = 'publish_unmarked';

    public const PUBLISHED_PLACEHOLDER = 'published_placeholder';

    public const DRAFT_COPIED = 'draft_copied';

    public const ORIGINAL_REVIEW_OPENED = 'original_review_opened';

    public const MANUALLY_PUBLISHED = 'manually_published';
}
