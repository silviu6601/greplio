<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use Illuminate\Support\Str;

class ReviewReplyDraftService
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function createDraftForReview(Review $review, array $options = []): ?ReviewReplyDraft
    {
        if ($review->is_answered || filled($review->owner_reply_text)) {
            return null;
        }

        $status = $review->is_risky
            ? ReviewReplyDraftStatus::NEEDS_APPROVAL
            : ReviewReplyDraftStatus::DRAFT;

        return ReviewReplyDraft::query()->firstOrCreate([
            'tenant_id' => $review->tenant_id,
            'review_id' => $review->id,
        ], [
            'location_id' => $review->location_id,
            'status' => $status,
            'draft_text' => $this->generateDraftText($review, $options),
            'generator_slug' => 'local-deterministic',
            'metadata' => [
                'brand_voice' => $this->brandVoice($options),
                'is_risky' => $review->is_risky,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function generateDraftText(Review $review, array $options): string
    {
        $reviewerName = filled($review->reviewer_name) ? $review->reviewer_name : 'there';
        $brandVoice = $this->brandVoice($options);

        $reply = "Hi {$reviewerName}, thank you for taking the time to share your feedback.";

        if ($review->rating >= 4) {
            $reply .= ' We are glad to hear you had a positive experience.';
        } else {
            $reply .= ' We are sorry your experience did not meet expectations, and we would like the opportunity to make it right.';
        }

        if (filled($brandVoice)) {
            $reply .= ' We will keep our response '.$brandVoice.'.';
        }

        return Str::limit($reply, 1000, '');
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function brandVoice(array $options): ?string
    {
        $brandVoice = $options['brand_voice'] ?? $options['brand_voice_summary'] ?? null;

        return filled($brandVoice) ? (string) $brandVoice : null;
    }
}
