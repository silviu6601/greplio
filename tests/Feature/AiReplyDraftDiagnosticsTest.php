<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class AiReplyDraftDiagnosticsTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.reply_draft_provider', 'rule_based');
        config()->set('services.greplio.openai_api_key', null);
        config()->set('services.openai.api_key', null);
        config()->set('services.greplio.openai_reply_model', null);
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        config()->set('services.greplio.ai_reply_prompt_version', 'v-test');
        config()->set('services.greplio.ai_reply_max_length', 900);
        config()->set('services.greplio.openai_reply_reasoning_effort', 'low');
        config()->set('services.greplio.openai_reply_max_output_tokens', null);
        config()->set('services.greplio.ai_reply_provider', 'local');
    }

    #[DataProvider('openAiStatusFailures')]
    public function test_openai_http_status_maps_to_safe_fallback_reason(int $status, string $errorCode, string $expectedReason): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'error' => [
                    'code' => $errorCode,
                    'type' => 'invalid_request_error',
                    'message' => 'Synthetic failure with Authorization: Bearer hidden and key sk-hidden.',
                ],
            ], $status),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('Provider: rule_based_v1')
            ->expectsOutput('Fallback used: yes')
            ->expectsOutput('Fallback reason: '.$expectedReason)
            ->expectsOutput('OpenAI status: '.$status)
            ->expectsOutput('OpenAI error code: '.$errorCode)
            ->doesntExpectOutputToContain('sk-hidden')
            ->doesntExpectOutputToContain('Bearer hidden')
            ->assertSuccessful();
    }

    public function test_output_text_extracts_successfully(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for bringing this to our attention. We are sorry for what you described at Greplio Diagnostics Location. The right team can review it carefully.',
            ]),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('Provider: openai_v2')
            ->expectsOutput('Fallback used: no')
            ->assertSuccessful();
    }

    public function test_output_content_text_value_extracts_successfully(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output' => [
                    [
                        'content' => [
                            [
                                'type' => 'output_text',
                                'text' => [
                                    'value' => 'Thank you for bringing this to our attention. We are sorry for what you described at Greplio Diagnostics Location. The right team can review it carefully.',
                                ],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('Provider: openai_v2')
            ->expectsOutput('Fallback used: no')
            ->assertSuccessful();
    }

    public function test_empty_success_response_maps_to_empty_response_with_safe_shape_diagnostics(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'status' => 'completed',
                'output' => [
                    [
                        'content' => [
                            [
                                'type' => 'refusal',
                                'text' => '',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
            '--verbose' => true,
        ])->expectsOutput('Fallback reason: openai_empty_response')
            ->expectsOutput('OpenAI status: 200')
            ->expectsOutput('OpenAI safe message: OpenAI returned an empty text response.')
            ->expectsOutput('fallback_reason: openai_empty_response')
            ->expectsOutput('response_has_output: yes')
            ->expectsOutput('output_item_count: 1')
            ->expectsOutput('content_item_count: 1')
            ->expectsOutput('content_types: refusal')
            ->expectsOutput('response_status: completed')
            ->expectsOutput('incomplete_reason: unknown')
            ->assertSuccessful();
    }

    public function test_incomplete_max_output_tokens_maps_to_safe_failure_reason(): void
    {
        $this->assertIncompleteResponseMapsTo(
            incompleteReason: 'max_output_tokens',
            expectedFailureReason: 'openai_incomplete_max_output_tokens',
        );
    }

    public function test_incomplete_content_filter_maps_to_safe_failure_reason(): void
    {
        $this->assertIncompleteResponseMapsTo(
            incompleteReason: 'content_filter',
            expectedFailureReason: 'openai_incomplete_content_filter',
        );
    }

    public function test_timeout_maps_to_openai_timeout(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::failedConnection('cURL error 28: Operation timed out after 20000 milliseconds'),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('Fallback reason: openai_timeout')
            ->expectsOutput('OpenAI status: unknown')
            ->assertSuccessful();
    }

    public function test_network_exception_maps_to_openai_network_error(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::failedConnection('Could not resolve host: api.openai.test'),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('Fallback reason: openai_network_error')
            ->expectsOutput('OpenAI status: unknown')
            ->assertSuccessful();
    }

    public function test_smoke_verbose_prints_safe_config_only(): void
    {
        $this->enableAi();
        config()->set('services.greplio.openai_api_key', null);
        config()->set('services.openai.api_key', 'fallback-openai-key');
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for bringing this to our attention. We are sorry for what you described at Greplio Diagnostics Location. The right team can review it carefully.',
            ]),
        ]);
        $result = $this->analysisResult([], [
            'review_text' => 'Bad service. token=secret https://profiles.example/private',
            'raw_payload' => [
                'payload_json' => 'raw DataForSEO JSON',
                'Authorization' => 'Bearer raw-secret',
            ],
        ]);

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
            '--verbose' => true,
        ])->expectsOutput('Provider: openai_v2')
            ->expectsOutput('Fallback used: no')
            ->expectsOutput('requested_provider: openai')
            ->expectsOutput('configured_provider: openai')
            ->expectsOutput('ai_enabled: yes')
            ->expectsOutput('has_api_key: yes')
            ->expectsOutput('has_model: yes')
            ->expectsOutput('model: gpt-test')
            ->expectsOutput('base_url: https://api.openai.test/[redacted]')
            ->expectsOutput('dry_run: no')
            ->doesntExpectOutputToContain('fallback-openai-key')
            ->doesntExpectOutputToContain('Generate one public review reply draft')
            ->doesntExpectOutputToContain('safe_input')
            ->doesntExpectOutputToContain('raw DataForSEO JSON')
            ->doesntExpectOutputToContain('profiles.example')
            ->doesntExpectOutputToContain('raw-secret')
            ->assertSuccessful();
    }

    public function test_successful_mocked_openai_response_uses_openai_provider_without_fallback(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output' => [
                    [
                        'content' => [
                            ['text' => 'Thank you for bringing this to our attention. We are sorry for what you described at Greplio Diagnostics Location. The right team can review it carefully.'],
                        ],
                    ],
                ],
            ]),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
        ])->expectsOutput('Provider: openai_v2')
            ->expectsOutput('Fallback used: no')
            ->assertSuccessful();
    }

    public function test_doctor_command_prints_safe_config_without_live_call_by_default(): void
    {
        $this->enableAi();
        Http::fake();

        $this->artisan('greplio:doctor-ai-reply')
            ->expectsOutput('ai_enabled: yes')
            ->expectsOutput('configured_provider: openai')
            ->expectsOutput('has_api_key: yes')
            ->expectsOutput('has_model: yes')
            ->expectsOutput('model: gpt-test')
            ->expectsOutput('base_url: https://api.openai.test/[redacted]')
            ->expectsOutput('prompt_version: v-test')
            ->expectsOutput('reasoning_effort: low')
            ->expectsOutput('max_output_tokens: null')
            ->expectsOutput('deprecated_max_length_present: yes')
            ->expectsOutput('deprecated_max_length_used: no')
            ->expectsOutput('live_check: skipped')
            ->doesntExpectOutputToContain('test-openai-key')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_doctor_live_uses_tiny_safe_prompt_and_reports_success(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'ok',
            ]),
        ]);

        $this->artisan('greplio:doctor-ai-reply', [
            '--live' => true,
        ])->expectsOutput('live_check: ok')
            ->doesntExpectOutputToContain('Return only: ok')
            ->doesntExpectOutputToContain('test-openai-key')
            ->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            $this->assertSame(64, $payload['max_output_tokens']);
            $this->assertGreaterThanOrEqual(64, $payload['max_output_tokens']);
            $this->assertSame('low', data_get($payload, 'reasoning.effort'));

            return true;
        });
    }

    public function test_doctor_live_failure_prints_mapped_safe_reason(): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'error' => [
                    'code' => 'project_not_allowed',
                    'message' => 'Project is not allowed to use this model.',
                ],
            ], 403),
        ]);

        $this->artisan('greplio:doctor-ai-reply', [
            '--live' => true,
        ])->expectsOutput('live_check: failed')
            ->expectsOutput('Fallback reason: openai_403_forbidden')
            ->expectsOutput('OpenAI status: 403')
            ->expectsOutput('OpenAI error code: project_not_allowed')
            ->expectsOutput('OpenAI safe message: Project is not allowed to use this model.')
            ->assertFailed();
    }

    public function test_legacy_ai_reply_provider_local_does_not_override_reply_draft_provider(): void
    {
        $this->enableAi();
        config()->set('services.greplio.ai_reply_provider', 'local');
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thank you for bringing this to our attention. We are sorry for what you described at Greplio Diagnostics Location. The right team can review it carefully.',
            ]),
        ]);
        $result = $this->analysisResult();

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
        ])->expectsOutput('Provider: openai_v2')
            ->expectsOutput('Fallback used: no')
            ->assertSuccessful();
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function openAiStatusFailures(): array
    {
        return [
            '401 auth' => [401, 'invalid_api_key', 'openai_401_auth'],
            '403 forbidden' => [403, 'project_not_allowed', 'openai_403_forbidden'],
            '404 model' => [404, 'model_not_found', 'openai_404_model_not_found'],
            '400 bad request' => [400, 'invalid_request_error', 'openai_400_bad_request'],
            '422 validation' => [422, 'validation_error', 'openai_422_validation_error'],
            '429 rate limit' => [429, 'rate_limit_exceeded', 'openai_429_rate_limit'],
            '500 server' => [500, 'server_error', 'openai_5xx'],
        ];
    }

    private function enableAi(): void
    {
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-test');
        config()->set('services.greplio.ai_reply_drafts_enabled', true);
    }

    private function assertIncompleteResponseMapsTo(string $incompleteReason, string $expectedFailureReason): void
    {
        $this->enableAi();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'status' => 'incomplete',
                'incomplete_details' => [
                    'reason' => $incompleteReason,
                ],
                'output' => [
                    [
                        'type' => 'message',
                    ],
                ],
            ]),
        ]);
        $result = $this->analysisResult([], [
            'review_text' => 'Bad service. token=secret https://profiles.example/private',
            'raw_payload' => [
                'Authorization' => 'Bearer raw-secret',
                'payload_json' => 'raw provider payload',
            ],
        ]);

        $this->artisan('greplio:test-ai-reply-draft', [
            '--tenant-id' => $result->tenant_id,
            '--review-id' => $result->review_id,
            '--provider' => 'openai',
            '--verbose' => true,
        ])->expectsOutput('Provider: rule_based_v1')
            ->expectsOutput('Fallback used: yes')
            ->expectsOutput('Fallback reason: '.$expectedFailureReason)
            ->expectsOutput('OpenAI status: 200')
            ->expectsOutput('OpenAI safe message: OpenAI returned an incomplete response.')
            ->expectsOutput('fallback_reason: '.$expectedFailureReason)
            ->expectsOutput('response_has_output: yes')
            ->expectsOutput('output_item_count: 1')
            ->expectsOutput('content_item_count: 0')
            ->expectsOutput('content_types: none')
            ->expectsOutput('response_status: incomplete')
            ->expectsOutput('incomplete_reason: '.$incompleteReason)
            ->expectsOutput('max_output_tokens_sent: unknown')
            ->expectsOutput('reasoning_effort: low')
            ->doesntExpectOutputToContain('openai_empty_response')
            ->doesntExpectOutputToContain('Generate one public review reply draft')
            ->doesntExpectOutputToContain('safe_input')
            ->doesntExpectOutputToContain('raw provider payload')
            ->doesntExpectOutputToContain('profiles.example')
            ->doesntExpectOutputToContain('raw-secret')
            ->assertSuccessful();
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
            'name' => 'Greplio Diagnostics Location',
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
