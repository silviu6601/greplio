<?php

namespace App\Services\Greplio\ReviewProviders\Yelp;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Step 14A — Yelp Fusion (official read-only reviews API).
 *
 * Legitimate production path: the customer provides a Yelp Fusion API key
 * (stored encrypted, never logged). V1 is READ / INTELLIGENCE FIRST — no
 * replies, no reports, no content writes. Reviews are normalized into the
 * canonical review model; sentiment/theme analysis is left to the existing
 * canonical analysis pipeline.
 */
class YelpReviewProvider implements ReviewProviderInterface
{
    public function providerSlug(): string
    {
        return 'yelp';
    }

    public function supportsReplyPublishing(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    public function fetchReviews(Location $location, ?ExternalLocationIdentity $identity = null, array $options = []): array
    {
        $apiKey = (string) config('services.greplio.reputation_sources.yelp.api_key', '');
        if ($apiKey === '') {
            throw new \RuntimeException('Yelp Fusion API key is not configured.');
        }

        $externalLocationId = (string) ($options['external_location_id'] ?? '');
        if ($externalLocationId === '') {
            throw new \RuntimeException('No Yelp business id configured for this location.');
        }

        $response = Http::withHeaders(['Authorization' => 'Bearer '.$apiKey, 'accept' => 'application/json'])
            ->get('https://api.yelp.com/v3/businesses/'.$externalLocationId.'/reviews', [
                'limit' => (int) ($options['limit'] ?? 20),
                'sort_by' => 'newest',
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Yelp reviews request failed with HTTP '.$response->status().'.');
        }

        $syncedAt = Carbon::now();
        $reviews = [];
        foreach (($response->json('reviews') ?? []) as $review) {
            $reviews[] = [
                'external_review_id' => (string) ($review['id'] ?? ''),
                'review_url' => (string) ($review['url'] ?? null),
                'reviewer_name' => ($review['user']['name'] ?? null) ? (string) $review['user']['name'] : null,
                'reviewer_profile_url' => ($review['user']['profile_url'] ?? null) ? (string) $review['user']['profile_url'] : null,
                'rating' => (int) ($review['rating'] ?? 0),
                'rating_max' => 5,
                'review_text' => (string) ($review['text'] ?? ''),
                'original_review_text' => null,
                'original_language' => null,
                'reviewed_at' => Carbon::parse((string) ($review['time_created'] ?? $syncedAt->toIso8601String()))->utc(),
                'owner_reply_text' => null,
                'owner_replied_at' => null,
                'is_answered' => false,
                'sentiment' => null,
                'is_risky' => false,
                'risk_score' => null,
                'synced_at' => $syncedAt,
                'raw_payload' => [
                    'provider' => $this->providerSlug(),
                    'source' => 'yelp',
                    'external_location_id' => $externalLocationId,
                    'identity_id' => $identity?->id,
                ],
            ];
        }

        return $reviews;
    }

    /**
     * @return array{rating: float|null, review_count: int|null}
     */
    public function fetchSourceMetrics(Location $location, string $externalLocationId): array
    {
        $apiKey = (string) config('services.greplio.reputation_sources.yelp.api_key', '');
        if ($apiKey === '') {
            return ['rating' => null, 'review_count' => null];
        }

        $response = Http::withHeaders(['Authorization' => 'Bearer '.$apiKey, 'accept' => 'application/json'])
            ->get('https://api.yelp.com/v3/businesses/'.$externalLocationId);

        if (! $response->successful()) {
            return ['rating' => null, 'review_count' => null];
        }

        return [
            'rating' => is_numeric($response->json('rating')) ? (float) $response->json('rating') : null,
            'review_count' => is_numeric($response->json('review_count')) ? (int) $response->json('review_count') : null,
        ];
    }
}
