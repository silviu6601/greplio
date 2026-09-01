<?php

namespace App\Services\Greplio\ReputationSources;

use App\Services\Greplio\ReviewProviders\ReviewSourceRegistry;
use Illuminate\Support\Carbon;

/**
 * Step 14A — normalize any provider review array into canonical review
 * attributes. Source and review identity are always preserved.
 *
 * @return array<string, mixed>
 */
class MultiSourceReviewNormalizer
{
    public function __construct(
        private readonly ReviewSourceRegistry $registry,
    ) {}

    /**
     * @param  array<string, mixed>  $providerReview
     * @return array<string, mixed>
     */
    public function toReviewAttributes(array $providerReview, int $tenantId, int $locationId, string $providerSlug, ?string $sourceLocationId): array
    {
        $source = $this->registry->sourceFor($providerSlug);
        $now = now();

        return [
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'provider_slug' => $providerSlug,
            'source' => $source,
            'source_location_id' => $sourceLocationId,
            'external_review_id' => (string) ($providerReview['external_review_id'] ?? ''),
            'review_url' => $providerReview['review_url'] ?? null,
            'reviewer_name' => $providerReview['reviewer_name'] ?? null,
            'reviewer_profile_url' => $providerReview['reviewer_profile_url'] ?? null,
            'reviewer_profile_image_url' => $providerReview['reviewer_profile_image_url'] ?? null,
            'rating' => isset($providerReview['rating']) ? (int) $providerReview['rating'] : null,
            'rating_max' => isset($providerReview['rating_max']) ? (int) $providerReview['rating_max'] : 5,
            'review_text' => $providerReview['review_text'] ?? null,
            'original_review_text' => $providerReview['original_review_text'] ?? null,
            'original_language' => $providerReview['original_language'] ?? null,
            'reviewed_at' => $this->dateOrNull($providerReview['reviewed_at'] ?? null),
            'owner_reply_text' => $providerReview['owner_reply_text'] ?? null,
            'owner_replied_at' => $this->dateOrNull($providerReview['owner_replied_at'] ?? null),
            'is_answered' => (bool) ($providerReview['is_answered'] ?? false),
            'sentiment' => $providerReview['sentiment'] ?? null,
            'is_risky' => (bool) ($providerReview['is_risky'] ?? false),
            'risk_score' => $providerReview['risk_score'] ?? null,
            'synced_at' => $this->dateOrNull($providerReview['synced_at'] ?? null) ?? $now,
            'source_synced_at' => $now,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'raw_payload' => $providerReview['raw_payload'] ?? null,
        ];
    }

    private function dateOrNull(mixed $value): ?Carbon
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return $value instanceof \DateTimeInterface ? Carbon::instance($value) : Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
