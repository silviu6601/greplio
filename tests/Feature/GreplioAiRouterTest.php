<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shared provider-agnostic Greplio AI router (mocked HTTP only; no real AI
 * calls, no provider writes).
 */
class GreplioAiRouterTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', []);
        /*
         * Step 45 — merge over the shipped provider config so capability flags
         * (e.g. strict JSON-schema support for the Responses API) survive the
         * test override. Replacing the array wholesale silently removed them.
         */
        config()->set('services.greplio.ai_manager.providers.deepseek', array_merge((array) config('services.greplio.ai_manager.providers.deepseek'), [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-flash',
        ]));
        config()->set('services.greplio.ai_manager.providers.openai', array_merge((array) config('services.greplio.ai_manager.providers.openai'), [
            'api_key' => 'test-openai-key',
            'base_url' => 'https://openai.test/v1',
            'protocol' => 'responses',
            'model' => 'gpt-test',
        ]));
    }

    public function test_deepseek_adapter_uses_configured_responses_protocol_and_server_side_auth(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_deepseek_1',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'plain output',
                    ]],
                ]],
                'usage' => [
                    'input_tokens' => 12,
                    'output_tokens' => 8,
                ],
            ]),
        ]);

        /*
         * Step 45 — semantic refresh: this test covers the provider protocol,
         * server-side auth and request payload shape. It returns prose, so it
         * must not request strict structured validation (that contract is
         * covered by GreplioAiResponsesShapeTest).
         */
        $result = app(GreplioAiRouter::class)->run(
            GreplioAiTask::GOOGLE_POST_COPY,
            [
                'system' => 'You write safe Google posts.',
                'messages' => [
                    ['role' => 'user', 'content' => 'Write a post about the August sale.'],
                ],
            ],
            [
                'structured' => false,
                'schema_name' => 'google_post',
                'schema' => [
                    'type' => 'object',
                    'required' => ['post_text'],
                    'properties' => ['post_text' => ['type' => 'string']],
                ],
                'max_output_tokens' => 500,
                'reasoning_effort' => 'low',
            ],
        );

        $this->assertInstanceOf(GreplioAiResult::class, $result);
        $this->assertSame('google_post_copy', $result->task);
        $this->assertSame('deepseek', $result->provider);
        $this->assertSame('deepseek-v4-flash', $result->model);
        $this->assertSame('responses', $result->protocol);
        $this->assertSame('plain output', $result->content);
        $this->assertSame('resp_deepseek_1', $result->requestId);
        $this->assertSame(12, $result->inputTokens);
        $this->assertSame(8, $result->outputTokens);
        $this->assertSame('completed', $result->finishReason);
        $this->assertNull($result->structured); // content is not JSON

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return str_ends_with($request->url(), '/responses')
                && $request->hasHeader('Authorization', 'Bearer test-deepseek-key')
                && ($payload['model'] ?? null) === 'deepseek-v4-flash'
                && ($payload['input'][0]['content'] ?? null) === 'You write safe Google posts.'
                && ($payload['input'][1]['content'] ?? null) === 'Write a post about the August sale.'
                && ($payload['max_output_tokens'] ?? null) === 500
                && data_get($payload, 'reasoning.effort') === 'low';
        });
    }

    /**
     * Step 45 / Step 45B — the structured-request contract moved out of the
     * prose-parsing test above (a structured request can no longer return
     * prose). The capability-aware data format is authoritative: DeepSeek does
     * not support native json_schema, so the request asks for a JSON object and
     * carries the schema contract in the instructions, then validates the
     * response locally against the same schema.
     */
    public function test_structured_request_uses_the_provider_data_format_and_validates_the_result(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_structured_1',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => '{"post_text":"Structured post"}']],
                ]],
            ]),
        ]);

        $result = app(GreplioAiRouter::class)->run(
            GreplioAiTask::GOOGLE_POST_COPY,
            ['prompt' => 'Write a post.'],
            [
                'structured' => true,
                'schema_name' => 'google_post',
                'schema' => [
                    'type' => 'object',
                    'required' => ['post_text'],
                    'properties' => ['post_text' => ['type' => 'string']],
                ],
                'max_output_tokens' => 500,
            ],
        );

        $this->assertSame(['post_text' => 'Structured post'], $result->structured);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            // DeepSeek is configured (and shipped) without native json_schema:
            // the Responses request uses the JSON-object data format and moves
            // the schema contract into the instructions.
            $instruction = collect($payload['input'] ?? [])
                ->pluck('content')
                ->implode(' ');

            return data_get($payload, 'text.format.type') === 'json_object'
                && ! isset($payload['text']['format']['name'])
                && ! isset($payload['text']['format']['strict'])
                && str_contains($instruction, 'post_text');
        });
    }

    public function test_deepseek_chat_completions_protocol_is_configurable(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.protocol', 'chat_completions');
        /*
         * Step 45 — the router and its provider adapters are container-bound,
         * so the protocol override only applies to a freshly resolved instance.
         * Forget the cached binding to prove the configuration is honoured.
         */
        app()->forgetInstance(GreplioAiRouter::class);

        Http::fake([
            'https://deepseek.test/chat/completions' => Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '{"post_text":"Chat post"}'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => [
                    'prompt_tokens' => 7,
                    'completion_tokens' => 3,
                ],
            ]),
        ]);

        $result = app(GreplioAiRouter::class)->run(
            GreplioAiTask::GOOGLE_POST_COPY,
            ['prompt' => 'Write a post.'],
            [
                'structured' => true,
                'schema_name' => 'google_post',
                'schema' => ['type' => 'object'],
                'max_output_tokens' => 300,
            ],
        );

        $this->assertSame('chat_completions', $result->protocol);
        $this->assertSame('{"post_text":"Chat post"}', $result->content);
        $this->assertSame(['post_text' => 'Chat post'], $result->structured);
        $this->assertSame(7, $result->inputTokens);
        $this->assertSame(3, $result->outputTokens);
        $this->assertSame('stop', $result->finishReason);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return str_ends_with($request->url(), '/chat/completions')
                && ($payload['max_tokens'] ?? null) === 300
                /*
                 * Step 45 — DeepSeek chat-completions uses the JSON-object
                 * fallback (the Responses API carries the strict JSON schema).
                 */
                && data_get($payload, 'response_format.type') === 'json_object'
                && ! isset($payload['text']);
        });
    }

    public function test_openai_provider_remains_available_for_manager_text_tasks(): void
    {
        config()->set('services.greplio.ai_manager.provider', 'openai');

        Http::fake([
            'https://openai.test/v1/responses' => Http::response([
                'id' => 'resp_openai_1',
                'status' => 'completed',
                'output_text' => 'OpenAI output',
                'usage' => [
                    'input_tokens' => 4,
                    'output_tokens' => 2,
                ],
            ]),
        ]);

        $result = app(GreplioAiRouter::class)->run(
            GreplioAiTask::MANAGER_REASONING,
            ['prompt' => 'Summarize.'],
        );

        $this->assertInstanceOf(GreplioAiResult::class, $result);
        $this->assertSame('openai', $result->provider);
        $this->assertSame('gpt-test', $result->model);
        $this->assertSame('responses', $result->protocol);
        $this->assertSame('OpenAI output', $result->content);

        Http::assertSent(function (Request $request): bool {
            return str_ends_with($request->url(), '/v1/responses')
                && $request->hasHeader('Authorization', 'Bearer test-openai-key')
                && ($request->data()['model'] ?? null) === 'gpt-test';
        });
    }

    public function test_task_provider_override_routes_only_that_task(): void
    {
        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', [
            GreplioAiTask::GOOGLE_POST_COPY => ['provider' => 'openai', 'model' => 'gpt-copy-test'],
        ]);

        Http::fake([
            'https://openai.test/v1/responses' => Http::response(['output_text' => 'routed to openai']),
        ]);

        $result = app(GreplioAiRouter::class)->run(
            GreplioAiTask::GOOGLE_POST_COPY,
            ['prompt' => 'Write copy.'],
        );

        $this->assertSame('openai', $result->provider);
        $this->assertSame('gpt-copy-test', $result->model);

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), 'openai.test')
                && ($request->data()['model'] ?? null) === 'gpt-copy-test';
        });
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'deepseek.test'));
    }

    public function test_deepseek_failure_does_not_fall_back_to_openai(): void
    {
        Http::fake([
            'https://deepseek.test/*' => Http::response(['error' => ['message' => 'boom']], 500),
            'https://openai.test/*' => Http::response(['output_text' => 'should never be used']),
        ]);

        try {
            app(GreplioAiRouter::class)->run(
                GreplioAiTask::GOOGLE_POST_COPY,
                ['prompt' => 'Write copy.'],
            );

            $this->fail('Expected GreplioAiException was not thrown.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_SERVER_ERROR, $exception->errorCategory);
        }

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai.test'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'deepseek.test'));
    }

    public function test_provider_error_is_normalized_with_safe_message(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'error' => [
                    'code' => 'rate_limit_exceeded',
                    'message' => 'You are sending requests too quickly.',
                ],
            ], 429),
        ]);

        try {
            app(GreplioAiRouter::class)->run(
                GreplioAiTask::REVIEW_REPLY,
                ['prompt' => 'Draft a reply.'],
            );

            $this->fail('Expected GreplioAiException was not thrown.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_RATE_LIMIT, $exception->errorCategory);
            $this->assertNotSame('You are sending requests too quickly.', $exception->getMessage());
        }
    }

    public function test_no_secrets_are_logged(): void
    {
        $captured = [];
        Log::listen(function (MessageLogged $event) use (&$captured): void {
            $captured[] = ['message' => $event->message, 'context' => $event->context];
        });

        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'error' => [
                    'code' => 'invalid_api_key',
                    'message' => 'Invalid API key provided.',
                ],
            ], 401),
        ]);

        try {
            app(GreplioAiRouter::class)->run(
                GreplioAiTask::MANAGER_REASONING,
                ['prompt' => 'Analyze.'],
            );
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_AUTH_ERROR, $exception->errorCategory);
        }

        $this->assertNotEmpty($captured);

        foreach ($captured as $entry) {
            $blob = json_encode($entry);
            $this->assertIsString($blob);
            $this->assertStringNotContainsString('test-deepseek-key', $blob);
            $this->assertStringNotContainsString('test-openai-key', $blob);
        }
    }

    public function test_unsupported_task_is_rejected_before_any_provider_call(): void
    {
        Http::fake();

        try {
            app(GreplioAiRouter::class)->run('not_a_real_task', ['prompt' => 'x']);

            $this->fail('Expected GreplioAiException was not thrown.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_UNSUPPORTED_TASK, $exception->errorCategory);
        }

        Http::assertNothingSent();
    }
}
