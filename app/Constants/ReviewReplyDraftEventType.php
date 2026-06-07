<?php

namespace App\Constants;

class ReviewReplyDraftEventType
{
    public const DRAFT_CREATED = 'draft_created';

    public const DRAFT_REGENERATED = 'draft_regenerated';

    public const DRAFT_APPROVED = 'draft_approved';

    public const DRAFT_REJECTED = 'draft_rejected';

    public const DRAFT_NEEDS_CHANGES = 'draft_needs_changes';

    public const READY_TO_PUBLISH = 'ready_to_publish';

    public const PUBLISH_BLOCKED = 'publish_blocked';

    public const PUBLISH_UNMARKED = 'publish_unmarked';

    public const PUBLISHED_PLACEHOLDER = 'published_placeholder';
}
