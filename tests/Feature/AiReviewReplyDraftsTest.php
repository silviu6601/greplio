<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ProviderRawPayload;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewReplies\ReviewReplyGeneratorResolver;
use App\Services\Greplio\ReviewReplies\RuleBasedReviewReplyGenerator;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class AiReviewReplyDraftsTest extends FeatureTest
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

    public function test_rule_based_provider_still_works(): void
    {
        Http::fake();

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertSame('rule_based_v1', $draft->generator_slug);
        $this->assertFalse($draft->metadata['ai_attempted']);
        $this->assertStringContainsString('right team', $draft->draft_text);
        Http::assertNothingSent();
    }

    public function test_provider_abstraction_defaults_to_rule_based(): void
    {
        $this->assertInstanceOf(
            RuleBasedReviewReplyGenerator::class,
            app(ReviewReplyGeneratorResolver::class)->resolve(),
        );
    }

    public function test_ai_disabled_means_no_external_call_even_when_openai_is_configured(): void
    {
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-test');
        Http::fake();

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertFalse($draft->metadata['ai_attempted']);
        Http::assertNothingSent();
    }

    public function test_ai_enabled_with_mocked_provider_creates_openai_v2_draft(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Thank you for sharing this feedback about Greplio Test Location. We are sorry the wait time was longer than expected.',
                        ],
                    ],
                ],
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'risk_level' => 'medium',
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
        ], [
            'review_text' => 'The wait time was too long.',
        ]));

        $this->assertSame('openai_v2', $draft->source);
        $this->assertSame('openai_v2', $draft->generator_slug);
        $this->assertSame('gpt-test', $draft->metadata['model']);
        $this->assertSame('v-test', $draft->metadata['prompt_version']);
        $this->assertTrue($draft->metadata['ai_attempted']);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertStringContainsString('wait time', $draft->draft_text);
        Http::assertSentCount(1);
    }

    public function test_generation_retries_once_when_quality_evaluator_fails(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::sequence()
                ->push([
                    'output_text' => 'Greplio Cafe coffee is the coffee choice for coffee lovers.',
                ])
                ->push([
                    'output_text' => "Thanks for reviewing Greplio Cafe. We're glad the coffee stood out.",
                ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
        ]);
        $result->location->update(['name' => 'Greplio Cafe']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertTrue($draft->metadata['quality_retry_used']);
        $this->assertTrue($draft->metadata['quality_evaluation']['passed']);
        $this->assertStringContainsString('Greplio Cafe', $draft->draft_text);
        $this->assertStringContainsString('coffee', strtolower($draft->draft_text));
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            $input = json_decode((string) $request->data()['input'], true, 512, JSON_THROW_ON_ERROR);

            if (data_get($input, 'safe_input.generation_attempt') !== 2) {
                return false;
            }

            $this->assertStringContainsString('Rewrite the reply from scratch', (string) data_get($input, 'safe_input.rewrite_instruction'));
            $this->assertStringContainsString('keyword-stuffed', (string) data_get($input, 'safe_input.rewrite_instruction'));

            return true;
        });
    }

    public function test_generation_retries_when_ai_reply_uses_wrong_language(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::sequence()
                ->push([
                    'output_text' => 'Thank you for the kind review of Berăria Veche. We are glad the food stood out.',
                ])
                ->push([
                    'output_text' => 'Mulțumim pentru recenzia despre Berăria Veche. Ne bucurăm că mâncarea v-a plăcut.',
                ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'ro',
            'topics' => ['mâncare'],
            'praise_categories' => ['mâncare'],
        ], [
            'rating' => 5,
            'review_text' => 'Mâncarea a fost foarte bună.',
            'original_language' => 'ro',
        ]);
        $result->location->update(['name' => 'Berăria Veche']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('ro', $draft->language);
        $this->assertTrue($draft->metadata['quality_retry_used']);
        $this->assertSame('ro', $draft->metadata['quality_evaluation']['language_expected']);
        $this->assertSame('ro', $draft->metadata['quality_evaluation']['language_detected']);
        $this->assertStringContainsString('Mulțumim', $draft->draft_text);
        Http::assertSentCount(2);
    }

    public function test_ai_failure_falls_back_to_rule_based_draft(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['error' => ['message' => 'Synthetic failure.']], 500),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'topics' => ['service'],
            'complaint_categories' => ['service'],
        ]));

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['ai_attempted']);
        $this->assertFalse($draft->metadata['ai_failed']);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_5xx', $draft->metadata['fallback_reason']);
        $this->assertSame(500, $draft->metadata['openai_status']);
        $this->assertSame('Synthetic failure.', $draft->metadata['openai_safe_message']);
        $this->assertStringContainsString('right team', $draft->draft_text);
    }

    public function test_fallback_is_saved_instead_of_failure_for_five_star_rating_only_review(): void
    {
        $draft = $this->draftAfterAiFailure([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => null,
            'original_review_text' => null,
        ]);

        $this->assertFallbackSaved($draft, 'Thank you for the 5-star rating');
    }

    public function test_fallback_is_saved_instead_of_failure_for_one_star_rating_only_review(): void
    {
        $draft = $this->draftAfterAiFailure([
            'sentiment' => 'negative',
            'risk_level' => 'medium',
            'risk_score' => 45,
            'topics' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 1,
            'review_text' => null,
            'original_review_text' => null,
        ]);

        $this->assertFallbackSaved($draft, "We're sorry your visit");
    }

    public function test_fallback_is_saved_instead_of_failure_for_written_positive_review(): void
    {
        $draft = $this->draftAfterAiFailure([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
        ]);

        $this->assertFallbackSaved($draft, 'Thank you');
        $this->assertStringContainsString('coffee', strtolower($draft->draft_text));
    }

    public function test_fallback_is_saved_instead_of_failure_for_written_negative_review(): void
    {
        $draft = $this->draftAfterAiFailure([
            'sentiment' => 'negative',
            'risk_level' => 'medium',
            'risk_score' => 45,
            'topics' => ['wait_time'],
            'complaint_categories' => ['wait_time'],
        ], [
            'rating' => 1,
            'review_text' => 'The wait time was too long.',
        ]);

        $this->assertFallbackSaved($draft, 'sorry');
        $this->assertStringContainsString('wait time', strtolower($draft->draft_text));
    }

    public function test_openai_429_rate_limit_is_retryable_and_uses_retry_path(): void
    {
        $this->enableAi();
        config()->set('services.greplio.openai_reply_max_attempts', 2);
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::sequence()
                ->push([
                    'error' => [
                        'type' => 'rate_limit_error',
                        'code' => 'rate_limit_exceeded',
                        'message' => 'Rate limit reached for requests.',
                    ],
                ], 429, ['Retry-After' => '2'])
                ->push([
                    'error' => [
                        'type' => 'rate_limit_error',
                        'code' => 'rate_limit_exceeded',
                        'message' => 'Rate limit reached for requests.',
                    ],
                ], 429, ['Retry-After' => '2']),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_429_rate_limit', $draft->metadata['fallback_reason']);
        $this->assertTrue($draft->metadata['openai_retryable']);
        $this->assertSame('rate_limit', $draft->metadata['openai_message_classification']);
        $this->assertSame('2', $draft->metadata['openai_retry_after']);
        $this->assertSame(2, $draft->metadata['openai_attempts']);
        Http::assertSentCount(2);
    }

    public function test_openai_429_insufficient_quota_is_not_retried(): void
    {
        $this->enableAi();
        config()->set('services.greplio.openai_reply_max_attempts', 3);
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'error' => [
                    'type' => 'insufficient_quota',
                    'code' => 'insufficient_quota',
                    'message' => 'You exceeded your current quota.',
                ],
            ], 429),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_429_insufficient_quota', $draft->metadata['fallback_reason']);
        $this->assertFalse($draft->metadata['openai_retryable']);
        $this->assertSame('insufficient_quota', $draft->metadata['openai_message_classification']);
        $this->assertSame(1, $draft->metadata['openai_attempts']);
        Http::assertSentCount(1);
    }

    public function test_openai_429_billing_limit_is_not_retried(): void
    {
        $this->enableAi();
        config()->set('services.greplio.openai_reply_max_attempts', 3);
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'billing_hard_limit_reached',
                    'message' => 'Your monthly usage limit or billing limit has been reached.',
                ],
            ], 429),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_429_billing_limit', $draft->metadata['fallback_reason']);
        $this->assertFalse($draft->metadata['openai_retryable']);
        $this->assertSame('billing_limit', $draft->metadata['openai_message_classification']);
        $this->assertSame(1, $draft->metadata['openai_attempts']);
        Http::assertSentCount(1);
    }

    public function test_successful_retry_clears_failure_state(): void
    {
        $this->enableAi();
        config()->set('services.greplio.openai_reply_max_attempts', 2);
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::sequence()
                ->push([
                    'error' => [
                        'type' => 'rate_limit_error',
                        'code' => 'rate_limit_exceeded',
                        'message' => 'Rate limit reached for requests.',
                    ],
                ], 429)
                ->push([
                    'output_text' => 'Thank you for sharing this feedback about Greplio Test Location. We are sorry the service missed the mark.',
                ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['ai_failed']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame(2, $draft->metadata['generator_metadata']['attempts']);
        Http::assertSentCount(2);
    }

    public function test_generation_falls_back_safely_if_quality_retry_still_fails(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::sequence()
                ->push([
                    'output_text' => 'Greplio Cafe coffee is the coffee choice for coffee lovers.',
                ])
                ->push([
                    'output_text' => 'Thank you for visiting Greplio Cafe. We are glad the price stood out.',
                ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee.',
        ]);
        $result->location->update(['name' => 'Greplio Cafe']);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertTrue($draft->metadata['quality_retry_used']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_unsafe_response', $draft->metadata['fallback_reason']);
        $this->assertStringContainsString('Greplio Cafe', $draft->draft_text);
        $this->assertStringNotContainsString('price', strtolower($draft->draft_text));
        Http::assertSentCount(2);
    }

    public function test_high_and_critical_ai_drafts_require_approval(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Thank you for bringing this to our attention. We are sorry for what you described at Greplio Test Location, and the right team can review it carefully.',
                        ],
                    ],
                ],
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'risk_level' => 'critical',
            'risk_score' => 95,
        ]));

        $this->assertTrue($draft->requires_approval);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
    }

    public function test_ai_input_excludes_raw_provider_payloads_profile_urls_images_tokens_and_secrets(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Thank you for sharing your feedback. We will share this with the local team.',
                        ],
                    ],
                ],
            ]),
        ]);
        $result = $this->analysisResult([
            'review_highlights' => [
                [
                    'feature' => 'service',
                    'assessment' => 'negative',
                    'profile_url' => 'https://profiles.example/private',
                    'profile_image_url' => 'https://images.example/private.jpg',
                    'images' => ['https://images.example/full.jpg'],
                    'token' => 'secret-token',
                ],
            ],
        ], [
            'review_text' => 'Bad wait time. token=secret cookie: abc123 https://profiles.example/private',
            'reviewer_profile_url' => 'https://profiles.example/private',
            'reviewer_profile_image_url' => 'https://images.example/private.jpg',
            'raw_payload' => [
                'Authorization' => 'Bearer secret',
                'cookie' => 'session=secret',
                'profile_url' => 'https://profiles.example/private',
            ],
        ]);
        ProviderRawPayload::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'payload_json' => [
                'payload_json' => 'raw DataForSEO JSON',
                'Authorization' => 'Bearer secret',
                'profile_image_url' => 'https://images.example/private.jpg',
            ],
        ]);

        app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result);

        Http::assertSent(function (Request $request): bool {
            $payload = json_encode($request->data(), JSON_THROW_ON_ERROR);

            $this->assertStringContainsString('Bad wait time', $payload);
            $this->assertStringContainsString('service', $payload);
            $this->assertStringNotContainsString('provider_raw_payloads', $payload);
            $this->assertStringNotContainsString('payload_json', $payload);
            $this->assertStringNotContainsString('DataForSEO', $payload);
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

    public function test_ai_input_includes_safe_local_seo_context_and_token_budget(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review. We are glad you enjoyed the brunch at Greplio Cafe.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['brunch', 'food_poisoning', 'refund'],
            'praise_categories' => ['friendly_service'],
            'complaint_categories' => [],
            'review_highlights' => [
                ['feature' => 'patio seating'],
                ['feature' => 'profile_url', 'profile_url' => 'https://profiles.example/private'],
            ],
        ], [
            'rating' => 5,
            'review_text' => 'Great brunch and friendly service.',
        ]);
        $result->location->update([
            'name' => 'Greplio Cafe',
            'city' => 'Austin',
            'state' => 'TX',
            'country' => 'US',
        ]);
        BrandVoiceSetting::factory()->create([
            'tenant_id' => $result->tenant_id,
            'approved_phrases' => ['Thank you for visiting Greplio Cafe'],
            'forbidden_phrases' => ['No worries'],
            'compliance_notes' => 'Do not offer incentives or ask for review changes.',
            'default_apology_style' => 'Acknowledge the concern without admitting fault.',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Cafe',
            'primary_category' => 'Restaurant',
            'additional_categories' => ['Breakfast Restaurant', 'refund help'],
            'main_image_url' => 'https://images.example/private.jpg',
            'raw_payload' => [
                'payload_json' => 'raw DataForSEO JSON',
            ],
        ]);

        app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();
            $json = json_encode($payload, JSON_THROW_ON_ERROR);

            $this->assertSame(500, $payload['max_output_tokens']);
            $this->assertLessThanOrEqual(700, $payload['max_output_tokens']);
            $this->assertSame('low', data_get($payload, 'reasoning.effort'));
            $this->assertStringContainsString('Write a helpful public reply to this customer review.', $payload['instructions']);
            $this->assertStringContainsString('Mention city/location only if it fits naturally.', $payload['instructions']);
            $this->assertStringContainsString('Make the reply naturally local/SEO/AEO-friendly when appropriate, but do not keyword-stuff.', $payload['instructions']);
            $this->assertStringContainsString('Never ask for review removal, review changes, or offer compensation, discounts, incentives, or gifts.', $payload['instructions']);
            $this->assertStringContainsString('Do not invent facts, services, products, amenities, staff roles, treatments, menu items, events, awards, offers, or locations.', $payload['instructions']);
            $this->assertStringContainsString('Greplio Cafe', $json);
            $this->assertStringContainsString('Austin', $json);
            $this->assertStringContainsString('Restaurant', $json);
            $this->assertStringContainsString('brunch', $json);
            $this->assertStringContainsString('friendly service', $json);
            $this->assertStringContainsString('Thank you for visiting Greplio Cafe', $json);
            $this->assertStringContainsString('No worries', $json);
            $this->assertStringContainsString('Do not offer incentives or ask for review changes.', $json);
            $this->assertStringContainsString('Acknowledge the concern without admitting fault.', $json);
            $this->assertStringContainsString('patio seating', $json);
            $this->assertStringNotContainsString('food poisoning', $json);
            $this->assertStringNotContainsString('refund help', $json);
            $this->assertStringNotContainsString('raw DataForSEO JSON', $json);
            $this->assertStringNotContainsString('profiles.example', $json);
            $this->assertStringNotContainsString('images.example', $json);

            return true;
        });
    }

    public function test_rating_only_ai_draft_falls_back_when_service_is_only_category_inference(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the 5-star rating. We are glad the service stood out at Greplio Cafe.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => null,
            'original_review_text' => null,
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Cafe',
            'primary_category' => 'Restaurant',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_unsafe_response', $draft->metadata['fallback_reason']);
        $this->assertStringNotContainsString('service', strtolower($draft->draft_text));
    }

    public function test_ai_draft_falls_back_when_cocktail_is_not_grounded(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for visiting us for cocktails. We appreciate your feedback.',
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit in Austin.',
        ]));

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_unsupported_details', $draft->metadata['fallback_reason']);
        $this->assertSame(['cocktails'], $draft->metadata['unsupported_terms']);
        $this->assertStringNotContainsStringIgnoringCase('cocktail', $draft->draft_text);
    }

    public function test_ai_draft_may_reference_cocktail_when_grounded_in_review_text(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review of Greplio Test Location. We are glad the cocktail stood out.',
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great cocktail.',
        ]));

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertStringContainsString('cocktail', $draft->draft_text);
    }

    public function test_bar_category_allows_cocktail_as_soft_category_compatible_term(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review of Greplio Bar. We are glad the cocktails and skyline stood out.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Bar',
            'primary_category' => 'Bar',
            'additional_categories' => [],
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertContains('cocktails', $draft->metadata['soft_unsupported_terms']);
        $this->assertContains('skyline', $draft->metadata['soft_unsupported_terms']);
        $this->assertNotEmpty($draft->metadata['grounding_warnings']);
    }

    public function test_dental_category_does_not_allow_cocktail_without_review_grounding(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for visiting our dental clinic. We are glad you enjoyed the cocktails.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Dental',
            'primary_category' => 'Dental Clinic',
            'additional_categories' => ['Dentist'],
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_unsupported_details', $draft->metadata['fallback_reason']);
        $this->assertContains('cocktails', $draft->metadata['unsupported_terms']);
    }

    public function test_dental_category_allows_appointment_and_cleaning_as_category_compatible_terms(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review. We are glad your appointment and cleaning went well.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Dental',
            'primary_category' => 'Dental Clinic',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertContains('appointment', $draft->metadata['soft_unsupported_terms']);
        $this->assertContains('cleaning', $draft->metadata['soft_unsupported_terms']);
    }

    public function test_hotel_category_allows_room_and_check_in_as_category_compatible_terms(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review. We are glad your room and check-in experience went smoothly.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Hotel',
            'primary_category' => 'Hotel',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertContains('room', $draft->metadata['soft_unsupported_terms']);
        $this->assertContains('check-in', $draft->metadata['soft_unsupported_terms']);
    }

    public function test_gym_category_allows_trainer_and_equipment_as_category_compatible_terms(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review. We are glad the trainer and equipment made your visit a good one.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Gym',
            'primary_category' => 'Gym',
            'additional_categories' => ['Fitness Center'],
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertContains('trainer', $draft->metadata['soft_unsupported_terms']);
        $this->assertContains('equipment', $draft->metadata['soft_unsupported_terms']);
    }

    public function test_global_generic_allow_list_does_not_contain_bar_specific_terms(): void
    {
        $service = app(ReviewReplyDraftService::class);
        $method = new \ReflectionMethod($service, 'genericAllowedWords');
        $method->setAccessible(true);

        $words = $method->invoke($service);

        $this->assertNotContains('cocktail', $words);
        $this->assertNotContains('cocktails', $words);
        $this->assertNotContains('music', $words);
        $this->assertNotContains('skyline', $words);
        $this->assertNotContains('atmosphere', $words);
    }

    public function test_ai_draft_falls_back_when_music_is_not_grounded(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for visiting. We are glad you enjoyed the music and appreciate your feedback.',
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => [],
            'praise_categories' => [],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great visit.',
        ]));

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_unsupported_details', $draft->metadata['fallback_reason']);
        $this->assertSame(['music'], $draft->metadata['unsupported_terms']);
        $this->assertStringNotContainsStringIgnoringCase('music', $draft->draft_text);
    }

    public function test_ai_draft_may_mention_business_name_and_city_when_provided(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for visiting Greplio Cafe during your Austin trip. We are glad the coffee stood out.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['coffee', 'location'],
            'praise_categories' => ['coffee'],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great coffee during our Austin trip.',
        ]);
        $result->location->update([
            'name' => 'Greplio Cafe',
            'city' => 'Austin',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('openai_v2', $draft->source);
        $this->assertFalse($draft->metadata['fallback_used']);
        $this->assertStringContainsString('Greplio Cafe', $draft->draft_text);
        $this->assertStringContainsString('Austin', $draft->draft_text);
    }

    public function test_ai_draft_falls_back_when_business_name_loses_diacritics(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Mulțumim pentru recenzie. Ne bucurăm că v-a plăcut terasa la Beraria Veche din Iasi.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'detected_language' => 'ro',
            'topics' => ['terasă'],
            'praise_categories' => ['terasă'],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Mi-a plăcut terasa.',
            'original_language' => 'ro',
        ]);
        $result->location->update([
            'name' => 'Berăria Veche',
            'city' => 'Iași',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertStringContainsString('Berăria Veche', $draft->draft_text);
        $this->assertStringNotContainsString('Beraria Veche', $draft->draft_text);
        $this->assertStringNotContainsString('Iasi', $draft->draft_text);
    }

    public function test_ai_prompt_limits_seo_terms_to_two_and_prefers_grounded_terms(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for the kind review. We appreciate you sharing your experience.',
            ]),
        ]);
        $result = $this->analysisResult([
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'topics' => ['brunch', 'cocktail', 'music'],
            'praise_categories' => ['friendly_service'],
            'complaint_categories' => [],
        ], [
            'rating' => 5,
            'review_text' => 'Great brunch, cocktail, music, and friendly service.',
        ]);
        $result->location->update([
            'name' => 'Greplio Cafe',
            'city' => 'Austin',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $result->tenant_id,
            'location_id' => $result->location_id,
            'business_name' => 'Greplio Cafe',
            'primary_category' => 'Restaurant',
            'additional_categories' => ['Breakfast Restaurant'],
        ]);

        app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($result->refresh());

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();
            $input = json_decode((string) $payload['input'], true, 512, JSON_THROW_ON_ERROR);
            $seoContext = data_get($input, 'safe_input.seo_context');

            $this->assertCount(2, $seoContext['seo_terms']);
            $this->assertEmpty(array_diff($seoContext['seo_terms'], $seoContext['grounded_review_terms']));
            $this->assertNotContains('Greplio Cafe', $seoContext['seo_terms']);
            $this->assertNotContains('Austin', $seoContext['seo_terms']);
            $this->assertNotContains('Restaurant', $seoContext['seo_terms']);
            $this->assertContains('Greplio Cafe', $seoContext['safe_business_terms']);
            $this->assertContains('Restaurant', $seoContext['safe_business_terms']);

            return true;
        });
    }

    public function test_ai_draft_text_is_sanitized_before_storage(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'This AI reply mentions risk score 99 and https://profiles.example/private.',
                        ],
                    ],
                ],
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult());

        $this->assertStringNotContainsStringIgnoringCase('AI', $draft->draft_text);
        $this->assertStringNotContainsStringIgnoringCase('risk score', $draft->draft_text);
        $this->assertStringNotContainsString('profiles.example', $draft->draft_text);
    }

    public function test_ai_draft_with_obvious_keyword_stuffing_falls_back_to_rule_based(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Service service service service at our service location.',
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'topics' => ['service'],
            'complaint_categories' => ['service'],
        ]));

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_unsafe_response', $draft->metadata['fallback_reason']);
        $this->assertStringNotContainsString('Service service service', $draft->draft_text);
    }

    public function test_ai_draft_with_invented_promotional_claim_falls_back_to_rule_based(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thanks for visiting our award-winning spa and best in town service.',
            ]),
        ]);

        $draft = app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult([
            'topics' => ['service'],
            'complaint_categories' => ['service'],
        ]));

        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertStringNotContainsString('award-winning', $draft->draft_text);
        $this->assertStringNotContainsString('best in town', $draft->draft_text);
    }

    public function test_command_no_ai_forces_rule_based(): void
    {
        $this->enableAi();
        Http::fake();
        $result = $this->analysisResult();

        $this->artisan('greplio:draft-review-replies', [
            '--tenant-id' => $result->tenant_id,
            '--no-ai' => true,
        ])->assertSuccessful();

        $draft = ReviewReplyDraft::query()->where('review_id', $result->review_id)->firstOrFail();
        $this->assertSame('rule_based_v1', $draft->source);
        Http::assertNothingSent();
    }

    public function test_command_ai_uses_mocked_ai_provider(): void
    {
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-test');
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => 'Thank you for sharing this feedback about Greplio Test Location. We are sorry the service missed the mark.',
                        ],
                    ],
                ],
            ]),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:draft-review-replies', [
            '--tenant-id' => $result->tenant_id,
            '--ai' => true,
        ])->assertSuccessful();

        $draft = ReviewReplyDraft::query()->where('review_id', $result->review_id)->firstOrFail();
        $this->assertSame('openai_v2', $draft->source);
        Http::assertSentCount(1);
    }

    public function test_command_dry_run_does_not_call_ai_or_write(): void
    {
        $this->enableAi();
        Http::fake();
        $result = $this->analysisResult();

        $this->artisan('greplio:draft-review-replies', [
            '--tenant-id' => $result->tenant_id,
            '--ai' => true,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $result->review_id)->count());
        Http::assertNothingSent();
    }

    public function test_reply_drafts_ui_does_not_expose_raw_payloads_or_prompts(): void
    {
        $resourceSource = file_get_contents((new \ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        $this->assertStringNotContainsString('ProviderRawPayload', $resourceSource);
        $this->assertStringNotContainsString('provider_raw_payloads', $resourceSource);
        $this->assertStringNotContainsString('payload_json', $resourceSource);
        $this->assertStringNotContainsString('profile_url', $resourceSource);
        $this->assertStringNotContainsString('profile_image_url', $resourceSource);
        $this->assertStringNotContainsString('prompt', strtolower($resourceSource));
    }

    /**
     * @param  array<string, mixed>  $analysisOverrides
     * @param  array<string, mixed>  $reviewOverrides
     */
    private function draftAfterAiFailure(array $analysisOverrides, array $reviewOverrides): ReviewReplyDraft
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['error' => ['message' => 'Synthetic failure.']], 500),
        ]);

        return app(ReviewReplyDraftService::class)->createOrUpdateDraftFromAnalysis($this->analysisResult($analysisOverrides, $reviewOverrides));
    }

    private function assertFallbackSaved(ReviewReplyDraft $draft, string $expectedText): void
    {
        $this->assertSame('rule_based_v1', $draft->source);
        $this->assertTrue($draft->metadata['ai_attempted']);
        $this->assertFalse($draft->metadata['ai_failed']);
        $this->assertTrue($draft->metadata['fallback_used']);
        $this->assertNull($draft->metadata['failure_reason']);
        $this->assertSame('openai_5xx', $draft->metadata['fallback_reason']);
        $this->assertStringContainsString($expectedText, $draft->draft_text);
    }

    private function enableAi(): void
    {
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-test');
        config()->set('services.greplio.ai_reply_drafts_enabled', true);
        config()->set('services.greplio.openai_reply_retry_sleep', false);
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
            'name' => 'Greplio Test Location',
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
