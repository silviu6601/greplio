<?php

namespace Tests\Feature;

use App\Models\Review;
use App\Services\Greplio\BundleSocial\SocialReviewIdentityClassifier;

class SocialReviewIdentityTest extends FeatureTest
{
    public function test_review_identity_classifier_requires_exact_external_id(): void
    {
        $review = Review::factory()->create([
            'external_review_id' => 'accounts/1/locations/2/reviews/3',
        ]);

        $classifier = app(SocialReviewIdentityClassifier::class);

        $this->assertSame('EXACT', $classifier->classify($review, [
            'externalReviewId' => 'accounts/1/locations/2/reviews/3',
        ]));
        $this->assertSame('UNMATCHED', $classifier->classify($review, [
            'externalReviewId' => 'accounts/1/locations/2/reviews/4',
        ]));
        $this->assertSame('UNMATCHED', $classifier->classify($review, null));
    }
}
