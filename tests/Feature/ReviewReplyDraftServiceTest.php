<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewSyncService;

class ReviewReplyDraftServiceTest extends FeatureTest
{
    public function test_safe_review_creates_reply_draft(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'safe-draft-review',
                'rating' => 5,
                'reviewer_name' => 'Alex',
                'review_text' => 'Great service.',
                'is_answered' => false,
            ]),
        ]), options: [
            'brand_voice' => 'warm and concise',
        ]);

        $review = Review::query()->where('external_review_id', 'safe-draft-review')->first();
        $draft = ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->where('review_id', $review->id)->first();

        $this->assertNotNull($draft);
        $this->assertSame(ReviewReplyDraftStatus::DRAFT, $draft->status);
        $this->assertStringContainsString('Hi there', $draft->draft_text);
        $this->assertSame('warm and concise', $draft->metadata['brand_voice']);
    }

    public function test_risky_review_requires_approval(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'risky-draft-review',
                'rating' => 1,
                'review_text' => 'This felt unsafe.',
                'is_answered' => false,
            ]),
        ]));

        $review = Review::query()->where('external_review_id', 'risky-draft-review')->first();
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->first();

        $this->assertTrue($review->is_risky);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
    }

    public function test_duplicate_draft_is_not_created_on_repeated_sync(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $provider = $this->provider([
            $this->reviewData([
                'external_review_id' => 'duplicate-draft-review',
                'rating' => 5,
                'review_text' => 'Helpful team.',
                'is_answered' => false,
            ]),
        ]);

        app(ReviewSyncService::class)->sync($location, $provider);
        app(ReviewSyncService::class)->sync($location, $provider);

        $review = Review::query()->where('external_review_id', 'duplicate-draft-review')->first();

        $this->assertSame(1, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->where('review_id', $review->id)->count());
    }

    public function test_existing_safe_draft_requires_approval_when_review_becomes_risky(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'escalating-draft-review',
                'rating' => 5,
                'review_text' => 'Helpful team.',
                'is_answered' => false,
            ]),
        ]));

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'escalating-draft-review',
                'rating' => 1,
                'review_text' => 'This was unsafe.',
                'is_answered' => false,
            ]),
        ]));

        $review = Review::query()->where('external_review_id', 'escalating-draft-review')->first();
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->first();

        $this->assertTrue($review->is_risky);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
        $this->assertTrue($draft->metadata['is_risky']);
        $this->assertArrayHasKey('risk_reapproval_required_at', $draft->metadata);
    }

    public function test_reply_drafts_are_tenant_isolated(): void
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
                'external_review_id' => 'tenant-a-draft-review',
                'rating' => 5,
                'review_text' => 'Great service.',
                'is_answered' => false,
            ]),
        ]));

        $this->assertSame(1, ReviewReplyDraft::query()->where('tenant_id', $tenantA->id)->where('location_id', $locationA->id)->count());
        $this->assertSame(0, ReviewReplyDraft::query()->where('tenant_id', $tenantB->id)->where('location_id', $locationB->id)->count());
    }

    public function test_existing_owner_reply_prevents_draft_creation(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->provider([
            $this->reviewData([
                'external_review_id' => 'answered-review',
                'rating' => 5,
                'review_text' => 'Great service.',
                'owner_reply_text' => 'Thank you for visiting.',
                'owner_replied_at' => now(),
                'is_answered' => true,
            ]),
        ]));

        $review = Review::query()->where('external_review_id', 'answered-review')->first();

        $this->assertSame(0, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->where('review_id', $review->id)->count());
    }

    private function reviewData(array $overrides = []): array
    {
        return array_merge([
            'external_review_id' => fake()->uuid(),
            'reviewer_name' => 'Customer',
            'rating' => 5,
            'rating_max' => 5,
            'review_text' => 'Helpful and professional service.',
            'reviewed_at' => now(),
            'owner_reply_text' => null,
            'owner_replied_at' => null,
            'is_answered' => false,
            'synced_at' => now(),
            'raw_payload' => [
                'source' => 'reply-draft-test',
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
                return 'reply-draft-test';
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
