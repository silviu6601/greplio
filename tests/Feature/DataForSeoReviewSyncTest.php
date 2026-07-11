<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;

class DataForSeoReviewSyncTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.ai_reply_drafts_enabled', true);
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-5.6-terra');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        config()->set('services.greplio.openai_reply_max_attempts', 1);
        config()->set('services.greplio.openai_reply_retry_sleep', false);

        Http::preventStrayRequests();
    }

    public function test_imported_written_review_uses_central_ai_service_and_saves_ai_source(): void
    {
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for sharing your feedback about the view and cocktails. We appreciate it.',
            ]),
        ]);

        $review = $this->syncReview($this->reviewData());
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('ai', $draft->resolvedGenerationSource());
        $this->assertSame('dataforseo', data_get($draft->metadata, 'import_source'));
        $this->assertSame('central_ai_reply_service', data_get($draft->metadata, 'generator'));
        $this->assertSame('gpt-5.6-terra', data_get($draft->metadata, 'model'));
        $this->assertSame(0, data_get($draft->metadata, 'google_api_calls'));
        $this->assertStringNotContainsString('Thank you for the kind review of', $draft->draft_text);
        Http::assertSentCount(1);
    }

    public function test_imported_review_saves_fallback_source_only_when_provider_fails(): void
    {
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['error' => ['message' => 'Unavailable']], 503),
        ]);

        $review = $this->syncReview($this->reviewData(reviewId: 'fallback-review'));
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('fallback', $draft->resolvedGenerationSource());
        $this->assertTrue((bool) data_get($draft->metadata, 'provider_attempted'));
        $this->assertFalse((bool) data_get($draft->metadata, 'provider_succeeded'));
        $this->assertNotNull(data_get($draft->metadata, 'fallback_reason'));
        $this->assertNotSame('unknown', $draft->resolvedGenerationSource());
    }

    public function test_rating_only_import_gets_short_ai_reply(): void
    {
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the 5-star rating. We truly appreciate your support.',
            ]),
        ]);

        $review = $this->syncReview($this->reviewData(reviewId: 'rating-only', text: null));
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('ai', $draft->resolvedGenerationSource());
        $this->assertLessThanOrEqual(30, str_word_count($draft->draft_text));
        $this->assertStringContainsString('5-star rating', $draft->draft_text);
    }

    public function test_import_with_google_owner_reply_does_not_create_or_overwrite_local_suggestion(): void
    {
        Http::fake();
        $reviewData = $this->reviewData(reviewId: 'answered-review');
        $reviewData['owner_answer'] = 'Thank you for visiting.';
        $reviewData['owner_reply_text'] = 'Thank you for visiting.';
        $reviewData['has_owner_answer'] = true;
        $reviewData['is_answered'] = true;

        $review = $this->syncReview($reviewData);

        $this->assertSame('Thank you for visiting.', $review->owner_answer);
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $review->id)->count());
        $this->assertNull(ReviewResource::suggestedReplySourceLabel($review));
        Http::assertNothingSent();
    }

    public function test_dataforseo_import_calls_central_import_generation_entrypoint(): void
    {
        Http::fake();
        $draftService = Mockery::mock(ReviewReplyDraftService::class);
        $draftService->shouldReceive('createDraftForImportedReview')
            ->once()
            ->withArgs(fn (Review $review, string $source): bool => $review->provider_slug === 'dataforseo' && $source === 'dataforseo')
            ->andReturnNull();
        $this->app->instance(ReviewReplyDraftService::class, $draftService);

        $this->syncReview($this->reviewData(reviewId: 'central-entrypoint'));
    }

    /**
     * @param  array<string, mixed>  $reviewData
     */
    private function syncReview(array $reviewData): Review
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'US']);
        $provider = Mockery::mock(ReviewProviderInterface::class);
        $provider->shouldReceive('providerSlug')->andReturn('dataforseo');
        $provider->shouldReceive('fetchReviews')->once()->andReturn([$reviewData]);

        app(ReviewSyncService::class)->sync($location, $provider);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com'));

        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('external_review_id', $reviewData['external_review_id'])
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewData(string $reviewId = 'written-review', ?string $text = 'Great view of the Empire State Building. Very good cocktail!'): array
    {
        return [
            'external_review_id' => $reviewId,
            'reviewer_name' => 'Taylor',
            'rating' => 5,
            'rating_max' => 5,
            'review_text' => $text,
            'original_review_text' => $text,
            'original_language' => 'en',
            'reviewed_at' => now(),
            'is_answered' => false,
            'has_owner_answer' => false,
            'synced_at' => now(),
        ];
    }
}
