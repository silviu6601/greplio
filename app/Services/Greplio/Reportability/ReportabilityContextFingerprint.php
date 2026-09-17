<?php

namespace App\Services\Greplio\Reportability;

use App\Models\Review;

/**
 * Step 27B — the stable fingerprint that decides whether a review needs a new
 * provider call.
 *
 * It covers exactly the inputs that can change the reportability decision:
 * the review content, the verified business context the engine receives, the
 * prompt version and the frozen policy pack (version AND hash). An identical
 * re-sync is therefore free, while a new policy pack or a materially changed
 * review triggers exactly one new analysis.
 */
class ReportabilityContextFingerprint
{
    /**
     * @param  array<string, mixed>  $policyPack
     */
    public function for(Review $review, array $policyPack, ?string $promptVersion = null): string
    {
        $review->loadMissing('location');
        $location = $review->location;
        $ownerReply = $review->owner_reply_text ?: $review->owner_answer;

        return hash('sha256', (string) json_encode([
            'prompt_version' => $promptVersion ?? ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'policy_pack_version' => $policyPack['version'] ?? null,
            'policy_pack_hash' => $policyPack['hash'] ?? null,
            'location_id' => (int) $review->location_id,
            'location_name' => (string) (data_get($location, 'name') ?? ''),
            'locality' => (string) data_get($location, 'locality', ''),
            'industry' => (string) data_get($location, 'industry', ''),
            'rating' => (string) $review->rating,
            'rating_max' => (string) $review->rating_max,
            'language' => (string) ($review->displayed_review_text_language
                ?? $review->original_language
                ?? $review->provider_review_language
                ?? ''),
            'review_text' => hash('sha256', (string) $review->review_text),
            'owner_reply' => hash('sha256', (string) $ownerReply),
            'answered' => $review->is_answered ? '1' : '0',
            'has_owner_answer' => $review->has_owner_answer ? '1' : '0',
            'payload' => (string) $review->source_payload_hash,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
