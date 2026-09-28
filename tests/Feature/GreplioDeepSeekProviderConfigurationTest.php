<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Ai\Providers\DeepSeekTextProvider;
use App\Services\Greplio\Forensics\ReviewReplyVNextBenchmarkService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;

/**
 * DeepSeek must be configured entirely from the environment: model, endpoint,
 * protocol and provider runtime settings (timeout, connect timeout, transport
 * retries). No model name or runtime setting may be hardcoded in app code.
 *
 * HTTP is always faked: these tests never call a real provider.
 */
class GreplioDeepSeekProviderConfigurationTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', []);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-pro',
            'timeout' => 180,
            'connect_timeout' => 10,
            'max_attempts' => 2,
        ]);
    }

    public function test_deepseek_model_comes_from_configuration(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_pro_1',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'pro model reply']],
                ]],
                'usage' => ['input_tokens' => 5, 'output_tokens' => 3],
            ]),
        ]);

        $result = app(GreplioAiRouter::class)->run(GreplioAiTask::REVIEW_REPLY, [
            'system' => 'system',
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ], ['max_output_tokens' => 100]);

        $this->assertSame('deepseek-v4-pro', $result->model);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return ($payload['model'] ?? null) === 'deepseek-v4-pro';
        });
    }

    public function test_deepseek_model_is_not_hardcoded_in_the_adapter(): void
    {
        $source = file_get_contents(app_path('Services/Greplio/Ai/Providers/DeepSeekTextProvider.php'));

        $this->assertIsString($source);
        $this->assertStringNotContainsString('deepseek-v4', $source);
        $this->assertStringNotContainsString('deepseek-chat', $source);
    }

    public function test_deepseek_runtime_settings_are_config_driven(): void
    {
        $provider = app(DeepSeekTextProvider::class);

        $this->assertSame(180, $this->callProtected($provider, 'timeout'));
        $this->assertSame(10, $this->callProtected($provider, 'connectTimeout'));
        $this->assertSame(2, $this->callProtected($provider, 'maxAttempts'));

        config()->set('services.greplio.ai_manager.providers.deepseek.timeout', 45);
        config()->set('services.greplio.ai_manager.providers.deepseek.connect_timeout', 3);
        config()->set('services.greplio.ai_manager.providers.deepseek.max_attempts', 1);

        $this->assertSame(45, $this->callProtected($provider, 'timeout'));
        $this->assertSame(3, $this->callProtected($provider, 'connectTimeout'));
        $this->assertSame(1, $this->callProtected($provider, 'maxAttempts'));
    }

    public function test_transport_retry_bound_comes_from_configuration(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.max_attempts', 1);

        Http::fake([
            'https://deepseek.test/responses' => Http::response(['error' => ['message' => 'server error']], 500),
        ]);

        try {
            app(GreplioAiRouter::class)->run(GreplioAiTask::REVIEW_REPLY, [
                'system' => 'system',
                'messages' => [['role' => 'user', 'content' => 'hello']],
            ]);
        } catch (\Throwable) {
            // The failure itself is asserted by the router test suite; here we
            // only care that the configured attempt bound is respected.
        }

        Http::assertSentCount(1);
    }

    public function test_env_example_documents_every_deepseek_setting(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $this->assertIsString($example);

        foreach ([
            'DEEPSEEK_API_KEY=',
            'DEEPSEEK_BASE_URL=',
            'DEEPSEEK_PROTOCOL=',
            'DEEPSEEK_MODEL=deepseek-v4-pro',
            'DEEPSEEK_TIMEOUT=',
            'DEEPSEEK_CONNECT_TIMEOUT=',
            'DEEPSEEK_MAX_ATTEMPTS=',
        ] as $key) {
            $this->assertStringContainsString($key, $example);
        }
    }

    public function test_insufficient_balance_is_reported_as_its_own_category(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'error' => ['message' => 'Insufficient Balance', 'type' => 'invalid_request_error'],
            ], 402),
        ]);

        try {
            app(GreplioAiRouter::class)->run(GreplioAiTask::REVIEW_REPLY, [
                'system' => 'system',
                'messages' => [['role' => 'user', 'content' => 'hello']],
            ]);

            $this->fail('Expected a normalized insufficient_balance exception.');
        } catch (GreplioAiException $exception) {
            $this->assertSame('insufficient_balance', $exception->errorCategory);
        }
    }

    public function test_rate_limited_requests_are_retried_with_backoff(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.max_attempts', 2);
        config()->set('services.greplio.ai_manager.providers.deepseek.retry_on_rate_limit', true);
        config()->set('services.greplio.ai_manager.providers.deepseek.rate_limit_delay_ms', 0);

        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push(['error' => ['message' => 'rate limited']], 429)
                ->push([
                    'id' => 'resp_after_429',
                    'status' => 'completed',
                    'output' => [[
                        'type' => 'message',
                        'content' => [['type' => 'output_text', 'text' => 'recovered reply']],
                    ]],
                    'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
                ]),
        ]);

        $result = app(GreplioAiRouter::class)->run(GreplioAiTask::REVIEW_REPLY, [
            'system' => 'system',
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ], ['max_output_tokens' => 50]);

        $this->assertSame('recovered reply', $result->content);
        Http::assertSentCount(2);
    }

    public function test_rate_limit_retry_can_be_disabled(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.max_attempts', 2);
        config()->set('services.greplio.ai_manager.providers.deepseek.retry_on_rate_limit', false);

        Http::fake([
            'https://deepseek.test/responses' => Http::response(['error' => ['message' => 'rate limited']], 429),
        ]);

        try {
            app(GreplioAiRouter::class)->run(GreplioAiTask::REVIEW_REPLY, [
                'system' => 'system',
                'messages' => [['role' => 'user', 'content' => 'hello']],
            ]);

            $this->fail('Expected a normalized rate_limit exception.');
        } catch (GreplioAiException $exception) {
            $this->assertSame('rate_limit', $exception->errorCategory);
        }

        Http::assertSentCount(1);
    }

    public function test_review_reply_benchmark_budgets_come_from_configuration(): void
    {
        config()->set('services.greplio.ai_manager.tasks.review_reply', [
            'max_output_tokens' => 1234,
            'judge_max_output_tokens' => 2345,
            'reasoning_effort' => 'medium',
        ]);

        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push([
                    'id' => 'resp_gen',
                    'status' => 'completed',
                    'output' => [[
                        'type' => 'message',
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode([
                                'review_type' => 'short_positive',
                                'relationship_goal' => 'RETAIN',
                                'cta_strategy' => 'RETURN_VISIT',
                                'cta_present' => true,
                                'cta_reason' => 'natural invitation',
                                'review_highlights' => ['great coffee'],
                                'business_facts_used' => ['Berăria Veche'],
                                'local_relevance_used' => ['Iași'],
                                'sensitive' => false,
                                'reply' => 'Thank you for the kind words about the coffee — we would love to welcome you back.',
                            ], JSON_UNESCAPED_UNICODE),
                        ]],
                    ]],
                ])
                ->push([
                    'id' => 'resp_judge',
                    'status' => 'completed',
                    'output' => [[
                        'type' => 'message',
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode([
                                'verdict' => 'APPROVE',
                                'score' => 95,
                                'score_human_natural_believable' => 19,
                                'score_specific_to_review' => 19,
                                'score_customer_relationship_empathy' => 14,
                                'score_cta_retention_recovery' => 14,
                                'score_business_understanding' => 10,
                                'score_natural_local_semantic_relevance' => 9,
                                'score_brand_voice' => 5,
                                'score_non_repetition' => 3,
                                'score_concision' => 2,
                                'fatal_unsupported_fact' => false,
                                'fatal_privacy_problem' => false,
                                'fatal_prohibited_review_manipulation' => false,
                                'fatal_sensitive_case_requiring_human' => false,
                                'cta_choice_appropriate' => true,
                                'missed_retention_or_recovery_opportunity' => false,
                                'issues' => [],
                                'retry_instructions' => '',
                            ]),
                        ]],
                    ]],
                ]),
        ]);

        app(ReviewReplyVNextBenchmarkService::class)->benchmark([
            'review' => ['review_id' => 1, 'location_id' => 10, 'rating' => 5, 'review_text' => 'Great coffee'],
            'business' => ['name' => 'Berăria Veche', 'city' => 'Iași'],
        ]);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return ($payload['max_output_tokens'] ?? null) === 1234
                && ($payload['reasoning']['effort'] ?? null) === 'medium';
        });

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return ($payload['max_output_tokens'] ?? null) === 2345;
        });
    }

    private function callProtected(object $provider, string $method): int
    {
        $reflection = new ReflectionMethod($provider, $method);

        /** @var int $value */
        $value = $reflection->invoke($provider);

        return $value;
    }
}
