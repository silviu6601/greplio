<?php

namespace App\Services\Greplio\ReviewProviders;

use App\Constants\ReviewSentiment;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use Illuminate\Support\Carbon;

class FakeReviewProvider implements ReviewProviderInterface
{
    public function providerSlug(): string
    {
        return 'fake';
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
        $syncedAt = Carbon::now();

        return [
            [
                'external_review_id' => 'fake-'.$location->id.'-1',
                'review_url' => $location->website_url,
                'reviewer_name' => 'Alex Morgan',
                'reviewer_profile_url' => null,
                'reviewer_profile_image_url' => null,
                'rating' => 5,
                'rating_max' => 5,
                'review_text' => 'Great service and a smooth visit.',
                'original_review_text' => null,
                'original_language' => 'en',
                'reviewed_at' => $syncedAt->copy()->subDays(3),
                'owner_reply_text' => null,
                'owner_replied_at' => null,
                'is_answered' => false,
                'sentiment' => ReviewSentiment::POSITIVE,
                'is_risky' => false,
                'risk_score' => null,
                'synced_at' => $syncedAt,
                'raw_payload' => [
                    'provider' => $this->providerSlug(),
                    'identity_id' => $identity?->id,
                    'source' => 'fake',
                ],
            ],
            [
                'external_review_id' => 'fake-'.$location->id.'-2',
                'review_url' => $location->website_url,
                'reviewer_name' => 'Jordan Lee',
                'reviewer_profile_url' => null,
                'reviewer_profile_image_url' => null,
                'rating' => 3,
                'rating_max' => 5,
                'review_text' => 'The team helped, but the wait was longer than expected.',
                'original_review_text' => null,
                'original_language' => 'en',
                'reviewed_at' => $syncedAt->copy()->subDay(),
                'owner_reply_text' => 'Thanks for the feedback.',
                'owner_replied_at' => $syncedAt->copy()->subHours(6),
                'is_answered' => true,
                'sentiment' => ReviewSentiment::NEUTRAL,
                'is_risky' => false,
                'risk_score' => null,
                'synced_at' => $syncedAt,
                'raw_payload' => [
                    'provider' => $this->providerSlug(),
                    'identity_id' => $identity?->id,
                    'source' => 'fake',
                ],
            ],
        ];
    }
}
