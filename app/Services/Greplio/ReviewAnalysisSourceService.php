<?php

namespace App\Services\Greplio;

use App\Models\Review;
use App\Models\ReviewAnalysisSource;

class ReviewAnalysisSourceService
{
    /**
     * @param  array<string, mixed>  $reviewData
     * @param  array<string, mixed>|null  $resultSummary
     */
    public function syncFromDataForSeoReview(Review $review, array $reviewData, ?array $resultSummary = null): ReviewAnalysisSource
    {
        $item = is_array($reviewData['raw_payload'] ?? null) ? $reviewData['raw_payload'] : [];

        return ReviewAnalysisSource::query()->updateOrCreate([
            'review_id' => $review->id,
            'source_provider_slug' => 'dataforseo',
        ], [
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'source_payload_hash' => $review->source_payload_hash,
            'input_json' => [
                'review_text' => $review->review_text,
                'original_review_text' => $review->original_review_text,
                'original_language' => $review->original_language,
                'rating_value' => $review->rating,
                'rating_max' => $review->rating_max,
                'reviewed_at' => $review->reviewed_at?->toISOString(),
                'owner_answer' => $review->owner_answer ?? $review->owner_reply_text,
                'original_owner_answer' => $review->original_owner_answer,
                'owner_answered_at' => ($review->owner_answered_at ?? $review->owner_replied_at)?->toISOString(),
                'has_owner_answer' => $review->has_owner_answer || $review->is_answered,
                'local_guide' => $review->local_guide,
                'reviewer_reviews_count' => $review->reviewer_reviews_count,
                'reviewer_photos_count' => $review->reviewer_photos_count,
                'images_count' => $review->images_count,
                'review_highlights' => $this->reviewHighlights($item),
                'business_title' => data_get($resultSummary, 'title'),
                'business_sub_title' => data_get($resultSummary, 'sub_title'),
                'cid' => data_get($resultSummary, 'cid'),
                'place_id' => data_get($resultSummary, 'place_id'),
            ],
            'input_schema_version' => 1,
            'generated_at' => now(),
            'expires_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<int, mixed>
     */
    private function reviewHighlights(array $item): array
    {
        $reviewHighlights = data_get($item, 'review_highlights');

        return is_array($reviewHighlights) ? array_values($reviewHighlights) : [];
    }
}
