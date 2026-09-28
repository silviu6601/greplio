<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Fixtures for the ACTUAL DeepSeek Responses shapes observed during Step 3B.1
 * integration (sanitized; no secrets, no auth). Provider parsing is
 * deterministic from these known schemas — production code never probes the
 * API at runtime.
 */
class GreplioAiResponsesShapeTest extends FeatureTest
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
            'model' => 'deepseek-v4-flash',
        ]);
    }

    public function test_normal_visible_output_via_output_text_part_parses(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_normal',
                'status' => 'completed',
                'output' => [
                    ['type' => 'reasoning', 'content' => [['type' => 'reasoning_text', 'text' => 'think...']]],
                    ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"post_text":"Hello."}']]],
                ],
                'usage' => [
                    'input_tokens' => 100,
                    'output_tokens' => 300,
                    'output_tokens_details' => ['reasoning_tokens' => 250],
                    'total_tokens' => 400,
                ],
            ]),
        ]);

        $result = $this->routerRun('{"post_text":"Hello."}');

        $this->assertSame('{"post_text":"Hello."}', $result->content);
        $this->assertSame(100, $result->inputTokens);
        $this->assertSame(300, $result->outputTokens);
        $this->assertSame(250, $result->reasoningTokens);
        $this->assertSame('completed', $result->finishReason);
        $this->assertSame(['post_text' => 'Hello.'], $result->structured);
    }

    public function test_text_content_part_type_is_supported(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'text', 'text' => 'plain text copy']],
                ]],
            ]),
        ]);

        $result = $this->routerRun('plain text copy', structured: false);

        $this->assertSame('plain text copy', $result->content);
    }

    public function test_top_level_output_text_string_is_supported(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'output_text' => 'top level output text',
                'output' => [],
            ]),
        ]);

        $result = $this->routerRun('top level output text', structured: false);

        $this->assertSame('top level output text', $result->content);
    }

    public function test_array_text_field_is_never_cast_to_string(): void
    {
        // Real DeepSeek responses echo the request's text config as
        // "text": {"format": ..., "verbosity": ...} with the visible output
        // living in output[].content[].output_text.
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'text' => ['format' => ['type' => 'json_schema'], 'verbosity' => 'low'],
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'real copy']],
                ]],
            ]),
        ]);

        $result = $this->routerRun('real copy', structured: false);

        $this->assertSame('real copy', $result->content);
        $this->assertStringNotContainsString('Array', $result->content);
    }

    public function test_reasoning_only_response_fails_safely_as_empty(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'status' => 'completed',
                'output' => [[
                    'type' => 'reasoning',
                    'content' => [['type' => 'reasoning_text', 'text' => 'long reasoning...']],
                ]],
                'usage' => [
                    'output_tokens' => 1200,
                    'output_tokens_details' => ['reasoning_tokens' => 1200],
                ],
            ]),
        ]);

        try {
            $this->routerRun('ignored');

            $this->fail('Expected empty response exception.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_EMPTY_RESPONSE, $exception->errorCategory);
        }

        Http::assertSentCount(1);
    }

    public function test_config_shaped_text_array_without_output_fails_empty(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'text' => [
                    'format' => ['type' => 'text'],
                    'verbosity' => 'low',
                ],
                'output' => [],
            ]),
        ]);

        try {
            $this->routerRun('ignored');

            $this->fail('Expected empty response exception.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_EMPTY_RESPONSE, $exception->errorCategory);
        }

        Http::assertSentCount(1);
    }

    public function test_flat_text_array_of_strings_is_concatenated(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'text' => ['a', 'b'],
                'output' => [],
            ]),
        ]);

        $result = $this->routerRun('ab', structured: false);

        $this->assertSame('ab', $result->content);
    }

    /*
     * Step 46 — the DeepSeek (no native json_schema) path.
     */

    public function test_single_named_envelope_is_unwrapped_before_schema_validation(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => '{"google_post_copy":{"post_text":"Hello."}}']],
                ]],
            ]),
        ]);

        $result = $this->routerRun('{"google_post_copy":{"post_text":"Hello."}}');

        $this->assertSame(['post_text' => 'Hello.'], $result->structured);
        Http::assertSentCount(1);
    }

    public function test_schema_instruction_requests_one_object_without_a_wrapper_key(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => '{"post_text":"Hello."}']],
                ]],
            ]),
        ]);

        $this->routerRun('{"post_text":"Hello."}');

        Http::assertSent(function (Request $request): bool {
            $instruction = collect($request->data()['input'] ?? [])->pluck('content')->implode(' ');

            return str_contains($instruction, 'no wrapper key')
                && str_contains($instruction, '"post_text"')
                && ! str_contains($instruction, 'object named');
        });
    }

    public function test_truncated_structured_output_fails_safely_as_empty_response(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'status' => 'incomplete',
                'incomplete_details' => ['reason' => 'max_output_tokens'],
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => '{"post_text": "cut off he']],
                ]],
                'usage' => [
                    'output_tokens' => 12000,
                    'output_tokens_details' => ['reasoning_tokens' => 11000],
                ],
            ]),
        ]);

        try {
            $this->routerRun('{"post_text": "cut off he');

            $this->fail('Expected empty response exception for a truncated object.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_EMPTY_RESPONSE, $exception->errorCategory);
        }

        Http::assertSentCount(1);
    }

    public function test_a_genuinely_wrong_payload_is_not_unwrapped_or_accepted(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => '{"something_else":{"note":"not the schema"}}']],
                ]],
            ]),
        ]);

        try {
            $this->routerRun('{"something_else":{"note":"not the schema"}}');

            $this->fail('Expected schema mismatch exception.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_EMPTY_RESPONSE, $exception->errorCategory);
            $this->assertStringContainsString('did not match', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_permanent_4xx_does_not_retry(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'error' => ['code' => 'invalid_api_key', 'message' => 'bad key'],
            ], 401),
        ]);

        try {
            $this->routerRun('x');

            $this->fail('Expected exception.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_AUTH_ERROR, $exception->errorCategory);
        }

        Http::assertSentCount(1);
    }

    public function test_5xx_gets_one_bounded_transport_retry(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push(['error' => ['message' => 'temporary']], 500)
                ->push([
                    'output' => [[
                        'type' => 'message',
                        'content' => [['type' => 'output_text', 'text' => 'retried ok']],
                    ]],
                ]),
        ]);

        $result = $this->routerRun('retried ok', structured: false);

        $this->assertSame('retried ok', $result->content);
        Http::assertSentCount(2);
    }

    /**
     * Step 45 — refresh to the current contract. The DeepSeek provider is
     * configured with `retry_on_rate_limit => true` (bounded: one transport
     * retry), so a 429 is retried once and then fails with the rate-limit
     * category. The previous expectation (no retry at all) predates that
     * configuration.
     */
    public function test_429_gets_one_bounded_retry_then_fails_with_rate_limit(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'error' => ['code' => 'rate_limit_exceeded', 'message' => 'slow down'],
            ], 429),
        ]);

        try {
            $this->routerRun('x');

            $this->fail('Expected exception.');
        } catch (GreplioAiException $exception) {
            $this->assertSame(GreplioAiException::CATEGORY_RATE_LIMIT, $exception->errorCategory);
        }

        Http::assertSentCount(2);
    }

    public function test_no_runtime_probe_requests_are_made(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'clean']],
                ]],
            ]),
        ]);

        $this->routerRun('clean', structured: false);

        Http::assertSent(function (Request $request): bool {
            return str_ends_with($request->url(), '/responses');
        });
        Http::assertSentCount(1);
    }

    private function routerRun(string $expectedContent, bool $structured = true): GreplioAiResult
    {
        return app(GreplioAiRouter::class)->run(
            GreplioAiTask::GOOGLE_POST_COPY,
            ['prompt' => 'Write copy.'],
            $structured ? [
                'structured' => true,
                'schema_name' => 'google_post_copy',
                'schema' => [
                    'type' => 'object',
                    'required' => ['post_text'],
                    'properties' => ['post_text' => ['type' => 'string']],
                ],
            ] : ['structured' => false],
        );
    }
}
