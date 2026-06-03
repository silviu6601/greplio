<?php

namespace Tests\Feature;

use App\Constants\ReviewRiskCategory;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewSyncService;

class ReviewRiskClassifierTest extends FeatureTest
{
    public function test_one_to_two_star_review_creates_risk_alert(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'low-rating-review',
                'rating' => 2,
                'review_text' => 'The visit was disappointing.',
                'is_answered' => true,
            ]),
        ]));

        $review = Review::query()->where('external_review_id', 'low-rating-review')->first();

        $this->assertTrue($review->is_risky);
        $this->assertNotNull($review->risk_score);
        $this->assertSame(1, ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->where('review_id', $review->id)
            ->where('category', ReviewRiskCategory::LOW_RATING)
            ->count());
    }

    public function test_risky_keywords_create_risk_alert(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'keyword-review',
                'rating' => 5,
                'review_text' => 'The lobby felt unsafe at night.',
                'is_answered' => true,
            ]),
        ]));

        $review = Review::query()->where('external_review_id', 'keyword-review')->first();
        $alert = ReviewRiskAlert::query()->where('review_id', $review->id)->first();

        $this->assertTrue($review->is_risky);
        $this->assertSame(ReviewRiskCategory::RISKY_KEYWORD, $alert->category);
        $this->assertSame('unsafe', $alert->matched_keyword);
    }

    public function test_duplicate_risk_alerts_are_not_created_on_repeated_sync(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $provider = $this->provider([
            $this->reviewData([
                'external_review_id' => 'duplicate-review',
                'rating' => 1,
                'review_text' => 'This felt unsafe.',
                'is_answered' => false,
            ]),
        ]);

        app(ReviewSyncService::class)->sync($location, $provider);
        app(ReviewSyncService::class)->sync($location, $provider);

        $review = Review::query()->where('external_review_id', 'duplicate-review')->first();

        $this->assertSame(1, Review::query()->where('external_review_id', 'duplicate-review')->count());
        $this->assertSame(3, ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->where('review_id', $review->id)->count());
    }

    public function test_risk_alerts_are_tenant_isolated(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        app(ReviewSyncService::class)->sync($locationA, $this->provider([
            $this->reviewData([
                'external_review_id' => 'tenant-a-risk-review',
                'rating' => 1,
                'review_text' => 'Unsafe service.',
                'is_answered' => true,
            ]),
        ]));

        $this->assertSame(2, ReviewRiskAlert::query()->where('tenant_id', $tenantA->id)->where('location_id', $locationA->id)->count());
        $this->assertSame(0, ReviewRiskAlert::query()->where('tenant_id', $tenantB->id)->where('location_id', $locationB->id)->count());
    }

    public function test_safe_positive_review_does_not_create_alert(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'safe-review',
                'rating' => 5,
                'review_text' => 'Excellent service and a friendly team.',
                'is_answered' => true,
            ]),
        ]));

        $review = Review::query()->where('external_review_id', 'safe-review')->first();

        $this->assertFalse($review->is_risky);
        $this->assertNull($review->risk_score);
        $this->assertSame(0, ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->count());
    }

    private function reviewData(array $overrides = []): array
    {
        return array_merge([
            'external_review_id' => fake()->uuid(),
            'rating' => 5,
            'rating_max' => 5,
            'review_text' => 'Helpful and professional service.',
            'reviewed_at' => now(),
            'is_answered' => true,
            'synced_at' => now(),
            'raw_payload' => [
                'source' => 'risk-test',
            ],
        ], $overrides);
    }

    private function provider(array $reviews): ReviewProviderInterface
    {
        return new class($reviews) implements ReviewProviderInterface
        {
            public function __construct(
                private array $reviews
            ) {}

            public function providerSlug(): string
            {
                return 'risk-test';
            }

            public function supportsReplyPublishing(): bool
            {
                return false;
            }

            public function fetchReviews(Location $location, $identity = null, array $options = []): array
            {
                return $this->reviews;
            }
        };
    }
}
