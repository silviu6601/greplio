<?php

namespace App\Services\Greplio\ReviewReplies\V2;

use App\Models\ReviewReplyDraft;

class ReviewReplyDisplayPresenter
{
    /**
     * Whether the suggested reply should be hidden from customer-facing UI.
     * Published rows (Google already has an owner reply) hide the local draft.
     */
    public function suggestedReplyHiddenForCustomer(ReviewReplyDraft $draft): bool
    {
        if ($draft->isGooglePublished()) {
            return true;
        }

        return (bool) data_get($draft->metadata, 'suggested_reply_hidden_for_published', false);
    }

    /**
     * The customer-facing status label for the reply row.
     */
    public function customerFacingStatusLabel(ReviewReplyDraft $draft): string
    {
        if ($draft->isGooglePublished()) {
            return 'Already replied on Google';
        }

        return match ($draft->resolvedGenerationSource()) {
            'ai' => 'A',
            'fallback' => 'F',
            'manual' => 'M',
            default => 'U',
        };
    }

    /**
     * The customer-facing reply source display.
     * For published rows that have a Google owner reply, show that.
     * For actionable rows, show the local draft.
     */
    public function customerFacingReplyText(ReviewReplyDraft $draft): ?string
    {
        if ($draft->isGooglePublished()) {
            return $draft->review?->owner_answer
                ?: $draft->review?->owner_reply_text
                ?: $draft->review?->original_owner_answer;
        }

        return $draft->draft_text;
    }

    /**
     * Whether the reply source label should be hidden in the customer UI.
     * For published rows, Reply Source is diagnostic only.
     */
    public function replySourceHiddenForCustomer(ReviewReplyDraft $draft): bool
    {
        return $draft->isGooglePublished();
    }

    /**
     * Whether this draft should be excluded from the "ready" count/banner.
     * Published rows are excluded.
     */
    public function excludedFromReadyCount(ReviewReplyDraft $draft): bool
    {
        return $draft->isGooglePublished();
    }
}
