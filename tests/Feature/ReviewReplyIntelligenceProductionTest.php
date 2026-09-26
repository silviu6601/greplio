<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Jobs\Greplio\GenerateReviewReplyDraftJob;
use App\Models\AiReplySetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\Forensics\ReviewReplyVNextBenchmarkService;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyQualityDirector;
use App\Services\Greplio\ReviewReplies\OpenAiReviewReplyGenerator;
use App\Services\Greplio\ReviewReplies\ReviewReplyGeneratorResolver;
use App\Services\Greplio\ReviewReplies\ReviewReplyIntelligenceGenerator;
use App\Services\Greplio\ReviewReplyDraftService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;

/**
 * Step 25C — production wiring of the approved review-reply intelligence engine.
 *
 * The engine itself is covered by ReviewReplyIterativeQualityLoopTest; these
 * tests cover the production contract: engine selection and rollback, queued
 * (never render-time) generation, the context the engine receives per review
 * type, provenance persistence, human control (manual edits, regeneration,
 * approval) and tenant isolation. No real provider call is made.
 */
class ReviewReplyIntelligenceProductionTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->configureIntelligenceEngine();
    }

    public function test_generator_resolver_selects_the_intelligence_engine_when_configured(): void
    {
        $this->assertTrue(app(ReviewReplyGeneratorResolver::class)->intelligenceEnabled());
        $this->assertInstanceOf(
            ReviewReplyIntelligenceGenerator::class,
            app(ReviewReplyGeneratorResolver::class)->resolve(),
        );
    }

    public function test_legacy_engine_remains_available_for_rollback(): void
    {
        config()->set('services.greplio.review_reply_engine', 'legacy');
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-test');

        $resolver = app(ReviewReplyGeneratorResolver::class);

        $this->assertFalse($resolver->intelligenceEnabled());
        $this->assertInstanceOf(OpenAiReviewReplyGenerator::class, $resolver->resolve(forceAi: true));
    }

    public function test_generation_is_queued_and_never_runs_during_the_request(): void
    {
        Queue::fake();
        Http::fake();

        $review = $this->reviewWithAnalysis();

        $queued = app(ReviewReplyDraftService::class)->queueDraftForReview($review, 'manual_generate', force: true);

        $this->assertTrue($queued);
        Queue::assertPushed(
            GenerateReviewReplyDraftJob::class,
            fn (GenerateReviewReplyDraftJob $job): bool => $job->reviewId === $review->id && $job->force === true,
        );
        Http::assertNothingSent();
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $review->id)->count());
    }

    public function test_the_queued_job_produces_a_draft_through_the_intelligence_engine(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Thank you for the kind words about our team and the new terrace.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $review = $this->reviewWithAnalysis(rating: 5, reviewText: 'Great team and the new terrace was lovely.');

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame(ReviewReplyIntelligenceGenerator::PROVIDER_SLUG, $draft->source);
        $this->assertSame(ReviewReplyIntelligenceGenerator::PROVIDER_SLUG, $draft->generator_slug);
        $this->assertSame('Thank you for the kind words about our team and the new terrace.', $draft->draft_text);
        $this->assertSame(ReviewReplyDraftStatus::PENDING_REVIEW, $draft->status);
        Http::assertSentCount(2);
    }

    public function test_the_selected_draft_persists_intelligence_provenance(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Generic first reply.', 1, 'RETAIN', 'SECOND_CHANCE'))
            ->push($this->judgeResponse('REVISE', 1, ['Mention the terrace.']))
            ->push($this->generatorResponse('Thank you for the kind words about our team and the terrace.', 2, 'WIN_BACK', 'TRY_AGAIN_AFTER_RESOLUTION'))
            ->push($this->judgeResponse('READY', 2))]);

        $review = $this->reviewWithAnalysis(rating: 4, reviewText: 'The team was friendly but the terrace was closed.');

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $metadata = (ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail())->metadata;
        $provenance = $metadata['review_reply_intelligence'] ?? null;

        $this->assertIsArray($provenance);
        $this->assertSame('review_reply_intelligence', $provenance['engine']);
        $this->assertSame('vnext-step25c-v1', $provenance['engine_version']);
        $this->assertSame('deepseek', $provenance['provider']);
        $this->assertSame('deepseek-v4-test', $provenance['model']);
        // The selected (second) candidate's strategy is the one recorded.
        $this->assertSame('WIN_BACK', $provenance['relationship_goal']);
        $this->assertSame('TRY_AGAIN_AFTER_RESOLUTION', $provenance['cta_strategy']);
        $this->assertSame(2, $provenance['generation_attempts']);
        $this->assertSame(2, $provenance['ready_on_attempt']);
        $this->assertSame(2, $provenance['selected_candidate_number']);
        $this->assertFalse($provenance['final_selector_required']);
        $this->assertSame('READY', $provenance['quality_director_decision']);
        $this->assertSame(['REVISE', 'READY'], array_column($provenance['quality_director_decisions'], 'decision'));
        $this->assertArrayHasKey('context_warnings', $provenance);
        $this->assertArrayHasKey('dimension_assessment', $provenance);
        $this->assertArrayHasKey('generated_at', $provenance);
        $this->assertSame('vnext-deepseek-step25a2-v1', $provenance['prompt_versions']['generator']);
    }

    public function test_the_final_selector_is_used_when_the_generation_limit_is_reached(): void
    {
        config()->set('services.greplio.ai_manager.tasks', ['review_reply' => ['max_generations' => 2]]);

        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Candidate one.', 1))
            ->push($this->judgeResponse('REVISE', 1, ['Too generic.']))
            ->push($this->generatorResponse('Candidate two is specific.', 2))
            ->push($this->judgeResponse('REVISE', 2, ['Minor closing weakness.']))
            ->push($this->selectorResponse(2))]);

        $review = $this->reviewWithAnalysis(rating: 3, reviewText: 'Mixed feelings about the visit.');

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();
        $provenance = $draft->metadata['review_reply_intelligence'];

        $this->assertSame('Candidate two is specific.', $draft->draft_text);
        $this->assertTrue($provenance['final_selector_required']);
        $this->assertSame(2, $provenance['selected_candidate_number']);
        $this->assertNull($provenance['ready_on_attempt']);
    }

    public function test_provider_interruption_falls_back_safely_and_never_publishes(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.max_attempts', 1);
        config()->set('services.greplio.ai_manager.providers.deepseek.retry_on_rate_limit', false);

        Http::fake(['https://deepseek.test/responses' => Http::response(['error' => ['message' => 'rate limited']], 429)]);

        $review = $this->reviewWithAnalysis();

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('fallback', $draft->metadata['generation_source']);
        $this->assertFalse((bool) $draft->metadata['provider_succeeded']);
        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $draft->publish_status);
        $this->assertNull($draft->published_at);
    }

    public function test_rating_only_reviews_send_no_invented_specificity_to_the_engine(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Thank you for the rating.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $review = $this->reviewWithAnalysis(rating: 5, reviewText: '');

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $prompt = $this->capturedGeneratorPrompt();

        $this->assertStringContainsString('"is_rating_only": true', $prompt);
        $this->assertStringContainsString('"review_text": null', $prompt);
        $this->assertStringContainsString('"review_type_hint": "rating_only"', $prompt);
        $this->assertStringContainsString('For a rating-only review, write ONE or TWO natural sentences', $prompt);
    }

    public function test_a_mixed_review_reaches_the_engine_as_mixed_without_sensitive_context(): void
    {
        $prompt = $this->generatorPromptFor(
            rating: 3,
            reviewText: 'The food was good but the wait was far too long.',
            riskLevel: 'medium',
        );

        $this->assertStringContainsString('"review_type_hint": "mixed"', $prompt);
        $this->assertStringContainsString('"risk_level": "medium"', $prompt);
        $this->assertStringContainsString('"risk_category": null', $prompt);
        // Medium risk is normal negative handling; sensitive-case rules are
        // reserved for high/critical or reportability context.
        $this->assertStringContainsString('"sensitive_case_context": false', $prompt);
    }

    public function test_a_negative_review_reaches_the_engine_as_negative_with_sensitivity_context(): void
    {
        $prompt = $this->generatorPromptFor(
            rating: 1,
            reviewText: 'The room was dirty and the manager was rude to us.',
            riskLevel: 'high',
        );

        // A high-risk negative review is routed to the sensitive/third-party
        // branch of the type hint, which is what drives the escalation rules.
        $this->assertStringContainsString('"review_type_hint": "sensitive_or_third_party"', $prompt);
        $this->assertStringContainsString('"risk_level": "high"', $prompt);
        $this->assertStringContainsString('"sensitive_case_context": true', $prompt);
        $this->assertStringContainsString('"complaint_categories"', $prompt);
    }

    public function test_a_low_risk_negative_review_reaches_the_engine_as_negative(): void
    {
        $prompt = $this->generatorPromptFor(
            rating: 2,
            reviewText: 'The coffee was cold and we had to wait a very long time for it.',
            riskLevel: 'low',
        );

        $this->assertStringContainsString('"review_type_hint": "negative"', $prompt);
        $this->assertStringContainsString('"sensitive_case_context": false', $prompt);
    }

    public function test_a_romanian_engine_reply_is_grammar_normalised_for_romanian(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse(
                'Îmi pare rău că așteptat 20 de minute și că remarcat doar acest aspect.',
                1,
            ))
            ->push($this->judgeResponse('READY', 1))]);

        $review = $this->reviewWithAnalysis(
            rating: 2,
            reviewText: 'Am așteptat 20 de minute.',
            riskLevel: 'high',
            language: 'ro',
        );

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('ro', $draft->review_language_code);
        $this->assertStringContainsString('că ai așteptat 20 de minute', $draft->draft_text);
        $this->assertStringContainsString('că ai remarcat', $draft->draft_text);
        $this->assertTrue((bool) $draft->metadata['language_quality_normalized']);
    }

    public function test_a_positive_review_reaches_the_engine_without_sensitive_context(): void
    {
        $prompt = $this->generatorPromptFor(
            rating: 5,
            reviewText: 'Everything was excellent from the moment we arrived, the team was very friendly and the food arrived quickly, so we will happily recommend this place to our friends and family.',
            riskLevel: 'none',
        );

        $this->assertStringContainsString('"review_type_hint": "detailed_positive"', $prompt);
        $this->assertStringContainsString('"sensitive_case_context": false', $prompt);
    }

    public function test_direct_contact_is_unavailable_without_a_verified_channel(): void
    {
        $prompt = $this->generatorPromptFor(
            rating: 2,
            reviewText: 'The booking was cancelled without notice.',
            riskLevel: 'high',
            locationAttributes: ['phone' => null, 'website_url' => null],
        );

        $this->assertStringContainsString('"direct_contact": {', $prompt);
        $this->assertStringContainsString('"available": false', $prompt);
    }

    public function test_direct_contact_is_available_when_a_channel_is_configured(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Please contact us so we can put this right.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $review = $this->reviewWithAnalysis(
            rating: 2,
            reviewText: 'The booking was cancelled without notice.',
            riskLevel: 'high',
            locationAttributes: ['phone' => null, 'website_url' => null],
        );

        AiReplySetting::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'enabled' => true,
            'offline_resolution_enabled' => true,
            'reply_contact_email' => 'manager@example.test',
            'reply_contact_label' => 'management team',
        ]);

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $prompt = $this->capturedGeneratorPrompt();

        $this->assertStringContainsString('"available": true', $prompt);
        $this->assertStringContainsString('"channel_type": "email"', $prompt);
        $this->assertStringContainsString('"source": "configured_reply_contact"', $prompt);
    }

    public function test_conflicting_location_context_is_withheld_from_the_engine(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Thank you for the visit.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $review = $this->reviewWithAnalysis(
            rating: 5,
            reviewText: 'Lovely evening with the family.',
            locationAttributes: ['city' => 'Miami', 'state' => 'Florida'],
        );

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'business_name' => 'Verified Bistro',
            'address' => 'Strada Palas 7, Iași 700051, Romania',
        ]);

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $prompt = $this->capturedGeneratorPrompt();

        $this->assertStringContainsString('"local_context_withheld": true', $prompt);
        // The conflicting stored city is withheld from the fields the writer may
        // use; only the context-truth warning records that the conflict exists.
        $this->assertStringContainsString('"city": null', $prompt);
        $this->assertStringContainsString('city_conflicts_with_verified_profile:Miami', $prompt);
        $this->assertStringContainsString('Do not mention any city, region or country', $prompt);

        $provenance = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail()->metadata['review_reply_intelligence'];
        $this->assertNotEmpty($provenance['context_warnings']);
    }

    public function test_a_manual_edit_is_preserved_by_queued_preparation(): void
    {
        Http::fake();
        Queue::fake();

        $review = $this->reviewWithAnalysis();
        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'draft_text' => 'Human written reply that must survive.',
        ]);

        $user = $this->createUser($review->tenant);
        app(ReviewReplyDraftService::class)->updateDraftText($draft, $user, $review->tenant, 'Human written reply that must survive.');

        $queued = app(ReviewReplyDraftService::class)->queueDraftForReview($review->refresh(), 'sync_prepare');

        $this->assertFalse($queued);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame('Human written reply that must survive.', $draft->refresh()->draft_text);
        $this->assertTrue((bool) $draft->refresh()->metadata['manually_edited']);
    }

    public function test_regeneration_is_refused_for_a_published_draft(): void
    {
        Queue::fake();

        $review = $this->reviewWithAnalysis();
        $user = $this->createUser($review->tenant);
        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
        ]);

        $this->expectException(InvalidArgumentException::class);

        app(ReviewReplyDraftService::class)->queueRegeneration($draft, $user, $review->tenant);
    }

    public function test_regeneration_of_an_approved_draft_is_an_explicit_queued_action(): void
    {
        Queue::fake();

        $review = $this->reviewWithAnalysis();
        $user = $this->createUser($review->tenant);
        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'status' => ReviewReplyDraftStatus::APPROVED,
            'draft_text' => 'Approved reply text.',
        ]);

        $queued = app(ReviewReplyDraftService::class)->queueRegeneration($draft, $user, $review->tenant);

        $this->assertTrue($queued);
        Queue::assertPushed(GenerateReviewReplyDraftJob::class);
        $this->assertSame('Approved reply text.', $draft->refresh()->draft_text);
    }

    public function test_generation_stays_inside_the_review_tenant_and_location(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Thanks for the feedback about this location.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $review = $this->reviewWithAnalysis();
        $otherReview = $this->reviewWithAnalysis();

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        $draft = ReviewReplyDraft::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame($review->tenant_id, $draft->tenant_id);
        $this->assertSame($review->location_id, $draft->location_id);
        $this->assertNotSame($otherReview->tenant_id, $draft->tenant_id);
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $otherReview->id)->count());
    }

    public function test_the_forensic_benchmark_runs_the_same_production_engine(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Benchmark reply.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $record = app(ReviewReplyVNextBenchmarkService::class)->benchmark([
            'review' => ['review_id' => 901, 'location_id' => 10, 'rating' => 5, 'review_text' => 'Great service.'],
            'business' => ['name' => 'Forensic Bistro'],
        ]);

        $this->assertSame('review_reply_intelligence', $record['engine']);
        $this->assertSame('vnext-step25c-v1', $record['engine_version']);
        $this->assertSame('Benchmark reply.', $record['final_reply']);
    }

    public function test_review_pages_render_without_any_provider_call(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'review_text' => 'Very good service.',
        ]);
        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)->assertOk();
        Livewire::test(ViewReview::class, ['record' => $review->getRouteKey()])->assertOk();
        Livewire::test(ListReviewReplyDrafts::class)->assertOk();

        Http::assertNothingSent();
    }

    public function test_a_queued_job_does_not_queue_twice_for_the_same_review(): void
    {
        Queue::fake();

        $review = $this->reviewWithAnalysis();

        $service = app(ReviewReplyDraftService::class);
        $this->assertTrue($service->queueDraftForReview($review, 'manual_generate', force: true));
        $this->assertTrue($service->queueDraftForReview($review, 'manual_generate', force: true));

        // The job is unique per review: the second click is deduplicated instead
        // of paying for the same generation twice.
        Queue::assertPushed(GenerateReviewReplyDraftJob::class, 1);
        $this->assertSame(
            'greplio:review-reply-draft:'.$review->id,
            (new GenerateReviewReplyDraftJob($review->id, true))->uniqueId(),
        );
    }

    protected function configureIntelligenceEngine(): void
    {
        config()->set('services.greplio.review_reply_engine', 'intelligence');
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', null);
        config()->set('services.greplio.openai_reply_model', 'gpt-test');
        config()->set('services.greplio.ai_reply_drafts_enabled', true);
        config()->set('services.greplio.ai_reply_max_length', 900);
        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', [
            'review_reply' => [
                'max_generations' => 3,
                'max_output_tokens' => 3000,
                'judge_max_output_tokens' => 4000,
                'selector_max_output_tokens' => 1500,
                'reasoning_effort' => 'low',
            ],
        ]);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-test',
            'timeout' => 60,
            'connect_timeout' => 5,
            'max_attempts' => 1,
            'retry_on_rate_limit' => false,
        ]);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    /**
     * Runs one production generation and returns the context packet the engine
     * received. The verification level is bounded to one generation so the
     * prompt captured is the first candidate's.
     */
    private function generatorPromptFor(int $rating, string $reviewText, string $riskLevel, array $locationAttributes = []): string
    {
        config()->set('services.greplio.ai_manager.tasks', [
            'review_reply' => ['max_generations' => 1, 'reasoning_effort' => 'low'],
        ]);

        Http::fake(['https://deepseek.test/responses' => Http::sequence()
            ->push($this->generatorResponse('Thanks for telling us what happened.', 1))
            ->push($this->judgeResponse('READY', 1))]);

        $review = $this->reviewWithAnalysis(
            rating: $rating,
            reviewText: $reviewText,
            riskLevel: $riskLevel,
            locationAttributes: $locationAttributes,
        );

        (new GenerateReviewReplyDraftJob($review->id, true, 'manual_generate'))->handle(app(ReviewReplyDraftService::class));

        return $this->capturedGeneratorPrompt();
    }

    /**
     * @param  array<string, mixed>  $locationAttributes
     */
    private function reviewWithAnalysis(
        int $rating = 5,
        string $reviewText = 'Great service from the team.',
        string $riskLevel = 'none',
        array $locationAttributes = [],
        string $language = 'en',
    ): Review {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'name' => 'Test Location',
        ], $locationAttributes));
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_text' => $reviewText,
            'original_language' => $language,
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);

        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'sentiment' => $rating >= 4 ? 'positive' : 'negative',
            'risk_level' => $riskLevel,
            'reply_needed' => true,
            'detected_language' => $language,
            'analyzed_at' => now(),
        ]);

        return $review->refresh();
    }

    /**
     * The verified context packet is sent to the provider as the user prompt, so
     * the recorded request is the strongest evidence of what the engine received.
     */
    private function capturedGeneratorPrompt(): string
    {
        $captured = '';

        Http::assertSent(function (Request $request) use (&$captured): bool {
            $contents = implode("\n", array_map(
                fn (array $message): string => (string) ($message['content'] ?? ''),
                (array) ($request->data()['input'] ?? []),
            ));

            if (str_contains($contents, 'Verified context for this review')) {
                $captured = $contents;
            }

            return true;
        });

        return $captured;
    }

    /**
     * @return array<string, mixed>
     */
    private function generatorResponse(string $reply, int $candidate, string $goal = 'STRENGTHEN_LOYALTY', string $cta = 'RETURN_VISIT'): array
    {
        return $this->textResponse(json_encode([
            'review_type' => 'positive',
            'relationship_goal' => $goal,
            'cta_strategy' => $cta,
            'cta_present' => true,
            'cta_reason' => 'Natural invitation.',
            'review_highlights' => ['team'],
            'business_facts_used' => [],
            'local_relevance_used' => [],
            'reply' => $reply,
            // Step 45 — required by the current generator schema; the fixture
            // predates the explicit sensitive-case flag.
            'sensitive' => false,
        ], JSON_UNESCAPED_UNICODE), 'resp_gen_'.$candidate);
    }

    /**
     * @param  array<int, string>  $problems
     * @return array<string, mixed>
     */
    private function judgeResponse(string $decision, int $candidate, array $problems = []): array
    {
        $assessment = [
            'decision' => $decision,
            'strengths' => ['Warm tone.'],
            'problems' => $problems,
            'specific_revision_instructions' => $decision === 'READY' ? '' : 'Use the detail the customer mentioned.',
        ];

        foreach (ReviewReplyQualityDirector::DIMENSIONS as $dimension) {
            $assessment[$dimension] = $decision === 'READY' ? 'PASS' : 'NEEDS_WORK';
        }

        return $this->textResponse(json_encode($assessment, JSON_UNESCAPED_UNICODE), 'resp_judge_'.$candidate);
    }

    /**
     * @return array<string, mixed>
     */
    private function selectorResponse(int $bestCandidateId): array
    {
        return $this->textResponse(json_encode([
            'best_candidate_id' => $bestCandidateId,
            'why_this_is_best' => 'Most specific and natural.',
            'remaining_minor_weaknesses' => 'None significant.',
        ], JSON_UNESCAPED_UNICODE), 'resp_selector');
    }

    /**
     * @return array<string, mixed>
     */
    private function textResponse(string $text, string $id): array
    {
        return [
            'id' => $id,
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [['type' => 'output_text', 'text' => $text]],
            ]],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ];
    }
}
