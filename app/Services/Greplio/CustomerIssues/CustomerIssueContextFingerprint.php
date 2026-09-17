<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Models\Review;

/**
 * Step 26B — the stable fingerprint that decides whether a review needs a new
 * provider call.
 *
 * It covers exactly the inputs that can change the classification: the review
 * content, the prompt version and the active recovery playbook. Recurrence is
 * deliberately NOT part of it, because counts are database facts that the
 * engine reads at render time; a new neighbouring review must never trigger a
 * paid re-analysis of every other review.
 */
class CustomerIssueContextFingerprint
{
    public function for(Review $review, ?string $playbookVersion): string
    {
        $ownerReply = $review->owner_reply_text ?: $review->owner_answer;

        return hash('sha256', (string) json_encode([
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'playbook_version' => $playbookVersion,
            'location_id' => (int) $review->location_id,
            'rating' => (string) $review->rating,
            'rating_max' => (string) $review->rating_max,
            'review_text' => hash('sha256', (string) $review->review_text),
            'owner_reply' => hash('sha256', (string) $ownerReply),
            'payload' => (string) $review->source_payload_hash,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
