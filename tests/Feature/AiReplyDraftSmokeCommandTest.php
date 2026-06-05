<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class AiReplyDraftSmokeCommandTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.reply_draft_provider', 'rule_based');
        config()->set('services.greplio.openai_api_key', null);
        config()->set('services.greplio.openai_reply_model', null);
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        config()->set('services.greplio.ai_reply_prompt_version', 'v-test');
        config()->set('services.greplio.ai_reply_max_length', 900);
    }

    public function test_default_smoke_test_generates_safe_preview_without_writing(): void
    {
        Http::fake();
        $result = $this->analysisResult([
            'risk_level' => 'medium',
            'risk_score' => 55,
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
        ], [
            'rating' => 2,
            'review_text' => 'Long wait. token=secret https://profiles.example/private',
        ]);

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
        ])->expectsOutput('Review ID: '.$result->review_id)
            ->expectsOutput('Location ID: '.$result->location_id)
            ->expectsOutput('Rating: 2')
            ->expectsOutput('Risk level: medium')
            ->expectsOutput('Provider: rule_based_v1')
            ->expectsOutput('Fallback used: no')
            ->expectsOutputToContain('Draft preview:')
            ->doesntExpectOutputToContain('secret')
            ->doesntExpectOutputToContain('profiles.example')
            ->assertSuccessful();

        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
        Http::assertNothingSent();
    }

    public function test_save_creates_or_updates_existing_reply_draft(): void
    {
        Http::fake();
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'rule_based',
            '--save' => true,
        ])->expectsOutput('Provider: rule_based_v1')
            ->assertSuccessful();

        $draft = ReviewReplyDraft::query()->where('review_id', $result->review_id)->firstOrFail();

        $this->assertSame($result->tenant_id, $draft->tenant_id);
        $this->assertSame($result->location_id, $draft->location_id);
        $this->assertSame('rule_based_v1', $draft->source);
        Http::assertNothingSent();
    }

    public function test_dry_run_wins_over_save_and_does_not_write(): void
    {
        Http::fake();
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--save' => true,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
        Http::assertNothingSent();
    }

    public function test_openai_provider_requires_enabled_key_and_model(): void
    {
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('OpenAI reply draft smoke tests require GREPLIO_AI_REPLY_DRAFTS_ENABLED=true, an API key, and a reply model.')
            ->assertFailed();
    }

    public function test_openai_smoke_test_uses_mocked_provider_without_writing_or_leaking_raw_fields(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Thank you for sharing your feedback. We are sorry the wait time affected your visit and will share this with the local team.',
                        ],
                    ],
                ],
            ]),
        ]);
        $result = $this->analysisResult([
            'risk_level' => 'medium',
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
            'review_highlights' => [
                [
                    'feature' => 'wait_time',
                    'assessment' => 'negative',
                    'profile_url' => 'https://profiles.example/private',
                    'profile_image_url' => 'https://images.example/private.jpg',
                    'token' => 'secret-token',
                ],
            ],
        ], [
            'rating' => 2,
            'review_text' => 'Bad wait. cookie: abc123 https://profiles.example/private',
            'reviewer_profile_url' => 'https://profiles.example/private',
            'reviewer_profile_image_url' => 'https://images.example/private.jpg',
            'raw_payload' => [
                'Authorization' => 'Bearer secret',
            ],
        ]);

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('Provider: openai_v2')
            ->expectsOutput('Fallback used: no')
            ->expectsOutputToContain('Draft preview:')
            ->doesntExpectOutputToContain('Bearer secret')
            ->doesntExpectOutputToContain('secret-token')
            ->doesntExpectOutputToContain('profiles.example')
            ->doesntExpectOutputToContain('images.example')
            ->assertSuccessful();

        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
        Http::assertSent(function (Request $request): bool {
            $payload = json_encode($request->data(), JSON_THROW_ON_ERROR);

            $this->assertStringContainsString('Bad wait', $payload);
            $this->assertStringContainsString('wait_time', $payload);
            $this->assertStringNotContainsString('provider_raw_payloads', $payload);
            $this->assertStringNotContainsString('payload_json', $payload);
            $this->assertStringNotContainsString('profiles.example', $payload);
            $this->assertStringNotContainsString('images.example', $payload);
            $this->assertStringNotContainsString('secret-token', $payload);
            $this->assertStringNotContainsString('Bearer secret', $payload);
            $this->assertStringNotContainsString('abc123', $payload);
            $this->assertStringNotContainsString('profile_url', $payload);
            $this->assertStringNotContainsString('profile_image_url', $payload);

            return true;
        });
    }

    public function test_review_lookup_is_tenant_scoped(): void
    {
        Http::fake();
        $result = $this->analysisResult();
        $otherTenant = $this->createTenant();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $otherTenant->id,
            '--review-id' => $result->review_id,
        ])->expectsOutput('No review was found for the provided tenant and review id.')
            ->assertFailed();

        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
        Http::assertNothingSent();
    }

    private function enableAi(): void
    {
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-test');
        config()->set('services.greplio.ai_reply_drafts_enabled', true);
    }

    /**
     * @param  array<string, mixed>  $analysisOverrides
     * @param  array<string, mixed>  $reviewOverrides
     */
    private function analysisResult(array $analysisOverrides = [], array $reviewOverrides = []): ReviewAnalysisResult
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Smoke Location',
        ]);
        $review = Review::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'The service was disappointing.',
            'original_language' => 'en',
            'is_answered' => false,
            'has_owner_answer' => false,
            'owner_answer' => null,
            'owner_reply_text' => null,
        ], $reviewOverrides));

        return ReviewAnalysisResult::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_version' => 'v1',
            'sentiment' => 'negative',
            'risk_score' => 75,
            'risk_level' => 'high',
            'reply_needed' => true,
            'detected_language' => 'en',
            'topics' => ['service'],
            'complaint_categories' => ['service'],
            'praise_categories' => [],
            'review_highlights' => [],
            'owner_reply_quality' => 'none',
            'recommended_action' => 'escalate_to_manager',
            'summary' => 'High-risk synthetic review mentioning service. Reply needed.',
            'analyzed_at' => now(),
        ], $analysisOverrides));
    }
}
