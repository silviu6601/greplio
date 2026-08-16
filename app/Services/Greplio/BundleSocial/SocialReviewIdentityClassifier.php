<?php

namespace App\Services\Greplio\BundleSocial;

use App\Models\Review;

class SocialReviewIdentityClassifier
{
    /**
     * @param  array<string, mixed>|null  $bundleReview
     */
    public function classify(Review $review, ?array $bundleReview): string
    {
        if ($bundleReview === null) {
            return 'UNMATCHED';
        }

        $bundleExternalId = (string) ($bundleReview['externalReviewId'] ?? '');
        $reviewExternalId = (string) $review->external_review_id;

        if ($bundleExternalId !== '' && $bundleExternalId === $reviewExternalId) {
            return 'EXACT';
        }

        return 'UNMATCHED';
    }
}
