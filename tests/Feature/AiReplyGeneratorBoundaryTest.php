<?php

namespace Tests\Feature;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Constants\ReviewReplyDraftStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\BrandVoiceSettingsService;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewReplyGenerators\LocalReviewReplyGenerator;
use App\Services\Greplio\ReviewReplyGenerators\ReviewReplyGeneratorResolver;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Support\Facades\Config;

class AiReplyGeneratorBoundaryTest extends FeatureTest
{
    public function test_rule_based_generator_still_works(): void
    {
        $tenant = $this->createTenant();
        $review = $this->review($tenant, [
            'reviewer_name' => 'Private Name',
            'rating' => 5,
        ]);

        app(ReviewSyncService::class)->sync($review->location, $this->provider($review));

        $replyDraft = ReviewReplyDraft::query()
            ->where('review_id', $review->id)
            ->first();

        $this->assertNotNull($replyDraft);
        $this->assertSame('rule_based_v1', $replyDraft->generator_slug);
        $this->assertStringContainsString('Thank you', $replyDraft->draft_text);
        $this->assertStringNotContainsString('Private Name', $replyDraft->draft_text);
    }

    public function test_resolver_defaults_to_local(): void
    {
        Config::set('services.greplio.ai_reply_provider', null);

        $this->assertInstanceOf(LocalReviewReplyGenerator::class, app(ReviewReplyGeneratorResolver::class)->resolve());
    }

    public function test_openai_provider_is_not_used_without_config(): void
    {
        Config::set('services.greplio.ai_reply_provider', 'openai');
        Config::set('services.greplio.ai_reply_model', null);
        Config::set('services.openai.api_key', null);

        $this->assertInstanceOf(LocalReviewReplyGenerator::class, app(ReviewReplyGeneratorResolver::class)->resolve());
    }

    public function test_risky_review_still_needs_approval(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(ReviewSyncService::class)->sync($location, $this->providerData([
            [
                'external_review_id' => 'risky-ai-boundary-review',
                'rating' => 1,
                'review_text' => 'This was unsafe.',
                'is_answered' => false,
            ],
        ]));

        $draft = ReviewReplyDraft::query()
            ->whereHas('review', fn ($query) => $query->where('external_review_id', 'risky-ai-boundary-review'))
            ->first();

        $this->assertNotNull($draft);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
    }

    public function test_forbidden_phrases_are_not_present_in_generated_draft(): void
    {
        $tenant = $this->createTenant();
        $review = $this->review($tenant, [
            'rating' => 5,
        ]);

        app(ReviewSyncService::class)->sync($review->location, $this->provider($review), options: [
            'brand_voice' => 'warm and concise',
            'forbidden_phrases' => ['we guarantee', 'refund', 'Private Name'],
        ]);

        $replyDraft = ReviewReplyDraft::query()
            ->where('review_id', $review->id)
            ->first();

        $this->assertNotNull($replyDraft);
        $this->assertStringNotContainsStringIgnoringCase('we guarantee', $replyDraft->draft_text);
        $this->assertStringNotContainsStringIgnoringCase('refund', $replyDraft->draft_text);
        $this->assertStringNotContainsString('Private Name', $replyDraft->draft_text);
    }

    public function test_tenant_brand_voice_summary_is_passed_into_generation_context(): void
    {
        $tenant = $this->createTenant();
        $review = $this->review($tenant, [
            'rating' => 5,
        ]);

        app(BrandVoiceSettingsService::class)->updateForTenant($tenant, [
            'tone' => BrandVoiceTone::LEGAL_SAFE,
            'response_length_preference' => BrandVoiceResponseLength::SHORT,
            'approved_phrases' => ['Thank you for sharing this'],
            'forbidden_phrases' => ['No worries'],
            'compliance_notes' => 'Do not admit liability.',
            'default_apology_style' => 'Acknowledge concerns without admitting fault.',
        ]);

        app(ReviewSyncService::class)->sync($review->location, $this->provider($review));

        $replyDraft = ReviewReplyDraft::query()
            ->where('review_id', $review->id)
            ->first();

        $this->assertNotNull($replyDraft);
        $this->assertStringContainsString('tone: legal-safe', $replyDraft->metadata['generator_context']['brand_voice']);
        $this->assertSame(['No worries'], $replyDraft->metadata['generator_context']['forbidden_phrases']);
        $this->assertStringNotContainsString('No worries', $replyDraft->draft_text);
    }

    private function review($tenant, array $overrides = []): Review
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        return Review::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_review_id' => fake()->uuid(),
            'provider_slug' => 'ai-boundary-test',
            'reviewer_name' => 'Private Name',
            'rating' => 5,
            'review_text' => 'Helpful service.',
            'is_answered' => false,
            'owner_reply_text' => null,
        ], $overrides));
    }

    private function provider(Review $review): ReviewProviderInterface
    {
        return $this->providerData([
            [
                'external_review_id' => $review->external_review_id,
                'rating' => $review->rating,
                'reviewer_name' => $review->reviewer_name,
                'review_text' => $review->review_text,
                'is_answered' => false,
            ],
        ]);
    }

    private function providerData(array $reviews): ReviewProviderInterface
    {
        return new class($reviews) implements ReviewProviderInterface
        {
            public function __construct(
                private array $reviews
            ) {}

            public function providerSlug(): string
            {
                return 'ai-boundary-test';
            }

            public function supportsReplyPublishing(): bool
            {
                return false;
            }

            public function fetchReviews(Location $location, $identity = null, array $options = []): array
            {
                return array_map(fn (array $review): array => array_merge([
                    'external_review_id' => fake()->uuid(),
                    'reviewer_name' => 'Customer',
                    'rating' => 5,
                    'rating_max' => 5,
                    'review_text' => 'Helpful service.',
                    'reviewed_at' => now(),
                    'owner_reply_text' => null,
                    'owner_replied_at' => null,
                    'is_answered' => false,
                    'synced_at' => now(),
                    'raw_payload' => [
                        'source' => 'ai-boundary-test',
                    ],
                ], $review), $this->reviews);
            }
        };
    }
}
