<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\AiReplySetting;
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

    public function test_import_with_global_ai_disabled_saves_provider_disabled(): void
    {
        Http::fake();
        config()->set('services.greplio.ai_reply_drafts_enabled', false);

        $review = $this->syncReview($this->reviewData(reviewId: 'global-disabled'));
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('fallback', $draft->resolvedGenerationSource());
        $this->assertSame('provider_disabled', data_get($draft->metadata, 'fallback_reason'));
        $this->assertFalse((bool) data_get($draft->metadata, 'provider_attempted'));
        $this->assertFalse((bool) data_get($draft->metadata, 'provider_succeeded'));
        $this->assertSame('dataforseo_import', data_get($draft->metadata, 'generation_trigger'));
        $this->assertFalse((bool) data_get($draft->metadata, 'ai_enabled_resolved'));
        $this->assertSame('env', data_get($draft->metadata, 'ai_enabled_source'));
        Http::assertNothingSent();
    }

    public function test_import_with_tenant_ai_setting_disabled_saves_provider_disabled(): void
    {
        Http::fake();
        $tenant = $this->createTenant();
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'enabled' => false,
            'provider' => AiReplySetting::PROVIDER_OPENAI,
        ]);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'US']);
        $provider = Mockery::mock(ReviewProviderInterface::class);
        $provider->shouldReceive('providerSlug')->andReturn('dataforseo');
        $provider->shouldReceive('fetchReviews')->once()->andReturn([$this->reviewData(reviewId: 'tenant-disabled')]);

        app(ReviewSyncService::class)->sync($location, $provider);

        $draft = ReviewReplyDraft::query()
            ->whereHas('review', fn ($q) => $q->where('external_review_id', 'tenant-disabled'))
            ->firstOrFail();

        $this->assertSame('fallback', $draft->resolvedGenerationSource());
        $this->assertSame('provider_disabled', data_get($draft->metadata, 'fallback_reason'));
        $this->assertFalse((bool) data_get($draft->metadata, 'provider_attempted'));
        $this->assertSame('dataforseo_import', data_get($draft->metadata, 'generation_trigger'));
        $this->assertFalse((bool) data_get($draft->metadata, 'ai_enabled_resolved'));
        $this->assertSame('tenant', data_get($draft->metadata, 'ai_enabled_source'));
        Http::assertNothingSent();
    }

    public function test_import_without_ai_reply_setting_row_falls_back_to_product_enabled_default(): void
    {
        $tenant = $this->createTenant();
        $this->assertSame(0, AiReplySetting::query()->where('tenant_id', $tenant->id)->count());

        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the wonderful feedback. We are glad you enjoyed your visit.',
            ]),
        ]);

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'US']);
        $provider = Mockery::mock(ReviewProviderInterface::class);
        $provider->shouldReceive('providerSlug')->andReturn('dataforseo');
        $provider->shouldReceive('fetchReviews')->once()->andReturn([$this->reviewData(reviewId: 'no-setting-row')]);

        app(ReviewSyncService::class)->sync($location, $provider);

        $review = Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('external_review_id', 'no-setting-row')
            ->firstOrFail();
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('ai', $draft->resolvedGenerationSource());
        $this->assertTrue((bool) data_get($draft->metadata, 'provider_attempted'));
        $this->assertTrue((bool) data_get($draft->metadata, 'provider_succeeded'));
        $this->assertSame('dataforseo_import', data_get($draft->metadata, 'generation_trigger'));
        $this->assertTrue((bool) data_get($draft->metadata, 'ai_enabled_resolved'));
        $this->assertSame('env', data_get($draft->metadata, 'ai_enabled_source'));
        Http::assertSentCount(1);
    }

    public function test_imported_draft_has_diagnostics_metadata(): void
    {
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thanks for the great review. We appreciate your kind words.',
            ]),
        ]);

        $review = $this->syncReview($this->reviewData(reviewId: 'diagnostics-test'));
        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('dataforseo_import', data_get($draft->metadata, 'generation_trigger'));
        $this->assertTrue((bool) data_get($draft->metadata, 'ai_enabled_resolved'));
        $this->assertNull(data_get($draft->metadata, 'ai_disabled_reason'));
        $this->assertSame('env', data_get($draft->metadata, 'ai_enabled_source'));
        $this->assertFalse((bool) data_get($draft->metadata, 'force_used'));
        $this->assertSame(0, data_get($draft->metadata, 'google_api_calls'));
    }

    public function test_import_never_calls_google_public_apis(): void
    {
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for your review.',
            ]),
        ]);

        $this->syncReview($this->reviewData(reviewId: 'no-google-calls'));

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness.googleapis.com')
            || str_contains($request->url(), 'businessprofileperformance.googleapis.com'));
    }

    public function test_published_rows_never_show_published_source_display(): void
    {
        Http::fake();
        $reviewData = $this->reviewData(reviewId: 'published-source-display');
        $reviewData['owner_answer'] = 'Thanks!';
        $reviewData['owner_reply_text'] = 'Thanks!';
        $reviewData['has_owner_answer'] = true;
        $reviewData['is_answered'] = true;

        $review = $this->syncReview($reviewData);

        // No draft created for already-answered review
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $review->id)->count());

        // Customer-facing label should not say "Published" for non-draft rows
        $this->assertNull(ReviewResource::suggestedReplySourceLabel($review));
        Http::assertNothingSent();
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
