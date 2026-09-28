<?php

namespace App\Services\Greplio\Ai\Providers;

use App\Services\Greplio\Ai\Contracts\GreplioAiTextProvider;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared OpenAI-compatible transport for Greplio AI text providers.
 *
 * Concrete providers (DeepSeek, OpenAI) supply their own configuration:
 * endpoint, key, model, and protocol. This class owns request building,
 * retries, response normalization, usage, and error categorization so domain
 * services never see provider payloads.
 */
abstract class AbstractOpenAiCompatibleTextProvider implements GreplioAiTextProvider
{
    protected const PROTOCOL_RESPONSES = 'responses';

    protected const PROTOCOL_CHAT_COMPLETIONS = 'chat_completions';

    abstract protected function baseUrl(): string;

    abstract protected function apiKey(): string;

    abstract protected function model(): string;

    abstract protected function protocol(): string;

    protected function timeout(): int
    {
        return max(1, (int) config("services.greplio.ai_manager.providers.{$this->providerSlug()}.timeout", 60));
    }

    protected function connectTimeout(): int
    {
        return max(1, (int) config("services.greplio.ai_manager.providers.{$this->providerSlug()}.connect_timeout", 5));
    }

    /**
     * Transport retry bound: 1 initial request + at most 1 bounded retry.
     * Retries happen ONLY for genuinely transient failures (connection
     * errors and 5xx). Permanent 4xx, valid-but-empty semantic responses
     * (e.g. reasoning-only output), and business/validation failures are
     * NEVER retried — they fail visibly. There is no content regeneration
     * loop and no runtime response-shape probing.
     */
    protected function maxAttempts(): int
    {
        return max(1, (int) config("services.greplio.ai_manager.providers.{$this->providerSlug()}.max_attempts", 2));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $options
     */
    /**
     * Step 40A.2 — provider capability. Providers without native json_schema
     * support (DeepSeek chat-completions) receive a JSON-object request with the
     * schema contract in the instructions, then the response is decoded and
     * validated locally against the same schema.
     */
    protected function supportsNativeJsonSchema(): bool
    {
        return true;
    }

    public function run(string $task, array $input, array $options = []): GreplioAiResult
    {
        if (blank($this->apiKey())) {
            throw GreplioAiException::notConfigured($this->providerSlug());
        }

        $startedAt = microtime(true);
        $protocol = $this->protocol();
        $model = (string) ($options['model'] ?? $this->model());
        $messages = $this->normalizeMessages($input);
        $structured = ($options['structured'] ?? false) === true;

        try {
            $response = $this->postWithRetry(
                $this->buildPayload($model, $protocol, $messages, $options, $structured),
            );
        } catch (ConnectionException $exception) {
            throw $this->normalizedNetworkFailure($task, $model, $protocol, $startedAt, $exception);
        } catch (Throwable $exception) {
            if ($exception instanceof GreplioAiException) {
                $this->logFailure($task, $model, $protocol, $startedAt, $exception);

                throw $exception;
            }

            throw $this->normalizedUnknownFailure($task, $model, $protocol, $startedAt, $exception);
        }

        if ($response->failed()) {
            throw $this->normalizedHttpFailure($task, $model, $protocol, $startedAt, $response);
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $content = $this->extractContent($json);

        if (blank($content)) {
            $exception = new GreplioAiException(
                GreplioAiException::CATEGORY_EMPTY_RESPONSE,
                'AI provider returned an empty response.',
            );
            $this->logFailure($task, $model, $protocol, $startedAt, $exception, $json, $response);

            throw $exception;
        }

        $result = new GreplioAiResult(
            task: $task,
            provider: $this->providerSlug(),
            model: $model,
            protocol: $protocol,
            content: $content,
            structured: $structured ? $this->structuredOrFail($content, $options) : null,
            requestId: $response->header('x-request-id') ?: data_get($json, 'id'),
            inputTokens: $this->inputTokens($json),
            outputTokens: $this->outputTokens($json),
            reasoningTokens: $this->reasoningTokens($json),
            latencyMs: (microtime(true) - $startedAt) * 1000,
            finishReason: $this->finishReason($json),
        );

        $this->logSuccess($result);

        return $result;
    }

    /**
     * Normalize a business input into a message list for the provider.
     *
     * @param  array<string, mixed>  $input
     * @return array<int, array{role: string, content: string}>
     */
    private function normalizeMessages(array $input): array
    {
        $messages = [];

        if (filled($input['system'] ?? null)) {
            $messages[] = ['role' => 'system', 'content' => (string) $input['system']];
        }

        if (is_array($input['messages'] ?? null)) {
            foreach ($input['messages'] as $message) {
                if (! is_array($message) || blank($message['content'] ?? null)) {
                    continue;
                }

                $messages[] = [
                    'role' => in_array($message['role'] ?? null, ['system', 'user', 'assistant', 'developer'], true)
                        ? $message['role']
                        : 'user',
                    'content' => (string) $message['content'],
                ];
            }
        } elseif (filled($input['prompt'] ?? null)) {
            $messages[] = ['role' => 'user', 'content' => (string) $input['prompt']];
        }

        return $messages;
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function buildPayload(string $model, string $protocol, array $messages, array $options, bool $structured): array
    {
        if ($protocol === self::PROTOCOL_CHAT_COMPLETIONS) {
            $payload = [
                'model' => $model,
                'messages' => $messages,
            ];

            if ($structured && filled($options['schema'] ?? null)) {
                if ($this->supportsNativeJsonSchema()) {
                    $payload['response_format'] = [
                        'type' => 'json_schema',
                        'json_schema' => [
                            'name' => (string) ($options['schema_name'] ?? 'structured_output'),
                            'strict' => true,
                            'schema' => $options['schema'],
                        ],
                    ];
                } else {
                    // DeepSeek and other OpenAI-compatible endpoints accept
                    // JSON-object mode only: the schema contract moves into the
                    // instructions and the response is validated locally.
                    $payload['response_format'] = ['type' => 'json_object'];
                    $payload['messages'] = $this->withSchemaInstruction(
                        $payload['messages'],
                        (string) ($options['schema_name'] ?? 'structured_output'),
                        (array) $options['schema'],
                    );
                }
            }

            if (filled($options['max_output_tokens'] ?? null)) {
                $payload['max_tokens'] = (int) $options['max_output_tokens'];
            }

            if (filled($options['reasoning_effort'] ?? null)) {
                $payload['reasoning_effort'] = (string) $options['reasoning_effort'];
            }

            return $payload;
        }

        if ($protocol !== self::PROTOCOL_RESPONSES) {
            throw GreplioAiException::unsupportedProtocol($protocol);
        }

        $payload = [
            'model' => $model,
            'input' => $messages,
        ];

        if ($structured && filled($options['schema'] ?? null)) {
            if ($this->supportsNativeJsonSchema()) {
                $payload['text'] = [
                    'format' => [
                        'type' => 'json_schema',
                        'name' => (string) ($options['schema_name'] ?? 'structured_output'),
                        'strict' => true,
                        'schema' => $options['schema'],
                    ],
                ];
            } else {
                // Step 40A.2 — capability-aware fallback for providers without
                // native json_schema (DeepSeek): ask for a JSON object and put the
                // schema contract in the instructions; the response is validated
                // locally against the same schema.
                $payload['text'] = ['format' => ['type' => 'json_object']];
                $payload['input'] = $this->withSchemaInstruction(
                    $payload['input'],
                    (string) ($options['schema_name'] ?? 'structured_output'),
                    (array) $options['schema'],
                );
            }
        }

        if (filled($options['max_output_tokens'] ?? null)) {
            $payload['max_output_tokens'] = (int) $options['max_output_tokens'];
        }

        if (filled($options['reasoning_effort'] ?? null)) {
            $payload['reasoning'] = ['effort' => (string) $options['reasoning_effort']];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postWithRetry(array $payload): Response
    {
        $attempts = max(1, $this->maxAttempts());
        $lastResponse = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::baseUrl($this->baseUrl())
                    ->withToken($this->apiKey())
                    ->acceptJson()
                    ->asJson()
                    ->timeout($this->timeout())
                    ->connectTimeout($this->connectTimeout())
                    ->post($this->endpoint(), $payload);
            } catch (ConnectionException) {
                if ($attempt >= $attempts) {
                    throw new ConnectionException('greplio_ai_network_error');
                }

                continue;
            }

            if (! $response->serverError() || $attempt >= $attempts) {
                if ($response->status() === 429 && $attempt < $attempts && $this->retryOnRateLimit()) {
                    $this->sleepForRateLimit($attempt, $response->header('Retry-After'));
                    $lastResponse = $response;

                    continue;
                }

                return $response;
            }

            $lastResponse = $response;
        }

        return $lastResponse ?? throw new GreplioAiException(
            GreplioAiException::CATEGORY_NETWORK_ERROR,
            'AI provider network error.',
        );
    }

    /**
     * Rate-limit retry is a provider runtime setting (config/env), never a
     * hardcoded behaviour: a bounded generation loop issues many calls and must
     * survive provider throttling instead of failing the review.
     */
    protected function retryOnRateLimit(): bool
    {
        return (bool) config("services.greplio.ai_manager.providers.{$this->providerSlug()}.retry_on_rate_limit", true);
    }

    private function sleepForRateLimit(int $attempt, ?string $retryAfter): void
    {
        $baseDelayMs = max(0, (int) config(
            "services.greplio.ai_manager.providers.{$this->providerSlug()}.rate_limit_delay_ms",
            2000,
        ));

        $delayMs = is_numeric($retryAfter) && (int) $retryAfter > 0
            ? (int) $retryAfter * 1000
            : $baseDelayMs * max(1, $attempt);

        $delayMs = min($delayMs, 20000);

        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }

    private function endpoint(): string
    {
        return $this->protocol() === self::PROTOCOL_CHAT_COMPLETIONS
            ? '/chat/completions'
            : '/responses';
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function extractContent(array $json): string
    {
        if ($this->protocol() === self::PROTOCOL_CHAT_COMPLETIONS) {
            $content = data_get($json, 'choices.0.message.content');

            return is_string($content) ? $content : '';
        }

        foreach (['output', 'choices'] as $key) {
            $items = $json[$key] ?? [];
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                $content = is_array($item) ? ($item['content'] ?? null) : null;
                if (! is_array($content)) {
                    continue;
                }

                foreach ($content as $part) {
                    if (! is_array($part)) {
                        continue;
                    }

                    $type = $part['type'] ?? null;
                    $text = $part['text'] ?? null;
                    if (in_array($type, ['output_text', 'text'], true) && is_string($text)) {
                        return $text;
                    }
                }
            }
        }

        $outputText = data_get($json, 'output_text');

        if (is_string($outputText)) {
            return $outputText;
        }

        $text = data_get($json, 'text');
        if (is_string($text)) {
            return $text;
        }

        if (is_array($text)) {
            // DeepSeek Responses echoes the request's text configuration as
            // {"format": ..., "verbosity": ...} — never treat that as content.
            if (array_key_exists('format', $text) || array_key_exists('verbosity', $text)) {
                return '';
            }

            $parts = [];

            foreach ($text as $part) {
                if (is_string($part)) {
                    $parts[] = $part;

                    continue;
                }

                if (is_array($part) && is_string($part['text'] ?? null)) {
                    $parts[] = $part['text'];
                }
            }

            return implode('', $parts);
        }

        return '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeStructured(string $content): ?array
    {
        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function structuredOrFail(string $content, array $options): array
    {
        $decoded = $this->decodeStructured($content);

        if ($decoded === null) {
            throw new GreplioAiException(
                GreplioAiException::CATEGORY_EMPTY_RESPONSE,
                'AI provider returned no valid JSON object.',
            );
        }

        $schema = $options['schema'] ?? null;

        /*
         * Step 46 — providers without native json_schema sometimes wrap the
         * payload in a single named envelope ({"content_opportunity": {...}})
         * even though the schema is the inner object. Unwrap one such envelope
         * before validating so a correctly-grounded answer is not discarded.
         */
        if (is_array($schema) && ! $this->matchesSchema($decoded, $schema)) {
            $unwrapped = $this->unwrapSingleEnvelope($decoded, $schema);

            if ($unwrapped !== null) {
                $decoded = $unwrapped;
            }
        }

        if (is_array($schema) && ! $this->matchesSchema($decoded, $schema)) {
            throw new GreplioAiException(
                GreplioAiException::CATEGORY_EMPTY_RESPONSE,
                'AI provider response did not match the requested schema.',
            );
        }

        return $decoded;
    }

    /**
     * Step 46 — if the decoded payload is a single-key envelope whose value is
     * the object the schema actually describes, return that inner object.
     * Bounded to one level so unrelated payloads are never reshaped.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private function unwrapSingleEnvelope(array $decoded, array $schema): ?array
    {
        if (($schema['type'] ?? null) !== 'object') {
            return null;
        }

        $keys = array_keys($decoded);

        if (count($keys) !== 1 || array_is_list($decoded)) {
            return null;
        }

        $inner = $decoded[$keys[0]] ?? null;

        if (is_array($inner) && ! array_is_list($inner) && $this->matchesSchema($inner, $schema)) {
            return $inner;
        }

        return null;
    }

    /**
     * Minimal local JSON-Schema check (object/array/string types + required keys)
     * used for the non-native structured-output fallback.
     *
     * @param  array<string, mixed>  $schema
     */
    private function matchesSchema(mixed $value, array $schema): bool
    {
        $type = $schema['type'] ?? null;

        if ($type === 'object') {
            if (! is_array($value) || array_is_list($value)) {
                return false;
            }

            foreach ((array) ($schema['required'] ?? []) as $key) {
                if (! array_key_exists($key, $value)) {
                    return false;
                }
            }

            foreach ((array) ($schema['properties'] ?? []) as $key => $property) {
                if (array_key_exists($key, $value) && ! $this->matchesSchema($value[$key], (array) $property)) {
                    return false;
                }
            }

            return true;
        }

        if ($type === 'array') {
            if (! is_array($value) || ! array_is_list($value)) {
                return false;
            }

            $items = $schema['items'] ?? null;

            foreach ($value as $item) {
                if (is_array($items) && ! $this->matchesSchema($item, $items)) {
                    return false;
                }
            }

            return true;
        }

        return match ($type) {
            'string' => is_string($value),
            'number', 'integer' => is_numeric($value),
            'boolean' => is_bool($value),
            default => true,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function withSchemaInstruction(array $messages, string $schemaName, array $schema): array
    {
        /*
         * Step 46 — the previous wording ("a JSON object named X") made the
         * model wrap its answer in a {"X": {...}} envelope, which then failed
         * schema validation and was misclassified as empty_response. Ask for
         * the schema object directly, with no wrapper key.
         */
        $instruction = 'Respond with exactly one JSON object (no wrapper key, no prose, no markdown) '
            .'that validates against this '.$schemaName.' JSON Schema: '
            .json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach ($messages as $index => $message) {
            if (($message['role'] ?? null) === 'system') {
                $messages[$index]['content'] = (string) ($message['content'] ?? '').' '.$instruction;

                return $messages;
            }
        }

        array_unshift($messages, ['role' => 'system', 'content' => $instruction]);

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function inputTokens(array $json): ?int
    {
        if ($this->protocol() === self::PROTOCOL_CHAT_COMPLETIONS) {
            $tokens = data_get($json, 'usage.prompt_tokens');

            return is_numeric($tokens) ? (int) $tokens : null;
        }

        $tokens = data_get($json, 'usage.input_tokens');

        return is_numeric($tokens) ? (int) $tokens : null;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function outputTokens(array $json): ?int
    {
        if ($this->protocol() === self::PROTOCOL_CHAT_COMPLETIONS) {
            $tokens = data_get($json, 'usage.completion_tokens');

            return is_numeric($tokens) ? (int) $tokens : null;
        }

        $tokens = data_get($json, 'usage.output_tokens');

        return is_numeric($tokens) ? (int) $tokens : null;
    }

    /**
     * Provider-specific reasoning token accounting. DeepSeek Responses reports
     * usage.output_tokens_details.reasoning_tokens and its output_tokens field
     * INCLUDES reasoning tokens (visible text = output_tokens - reasoning_tokens).
     *
     * @param  array<string, mixed>  $json
     */
    private function reasoningTokens(array $json): ?int
    {
        if ($this->protocol() === self::PROTOCOL_CHAT_COMPLETIONS) {
            return null;
        }

        $tokens = data_get($json, 'usage.output_tokens_details.reasoning_tokens');

        return is_numeric($tokens) ? (int) $tokens : null;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function finishReason(array $json): ?string
    {
        if ($this->protocol() === self::PROTOCOL_CHAT_COMPLETIONS) {
            $reason = data_get($json, 'choices.0.finish_reason');

            return is_string($reason) ? $reason : null;
        }

        $status = data_get($json, 'status');

        return is_string($status) ? $status : null;
    }

    private function normalizedNetworkFailure(string $task, string $model, string $protocol, float $startedAt, Throwable $exception): GreplioAiException
    {
        $normalized = new GreplioAiException(
            GreplioAiException::CATEGORY_NETWORK_ERROR,
            'AI provider network error.',
            $exception,
        );
        $this->logFailure($task, $model, $protocol, $startedAt, $normalized);

        return $normalized;
    }

    private function normalizedUnknownFailure(string $task, string $model, string $protocol, float $startedAt, Throwable $exception): GreplioAiException
    {
        $normalized = new GreplioAiException(
            GreplioAiException::CATEGORY_UNKNOWN,
            'AI provider request failed.',
            $exception,
        );
        $this->logFailure($task, $model, $protocol, $startedAt, $normalized);

        return $normalized;
    }

    private function normalizedHttpFailure(string $task, string $model, string $protocol, float $startedAt, Response $response): GreplioAiException
    {
        $category = match (true) {
            $response->status() === 401, $response->status() === 403 => GreplioAiException::CATEGORY_AUTH_ERROR,
            $response->status() === 429 => GreplioAiException::CATEGORY_RATE_LIMIT,
            $response->status() === 402 => GreplioAiException::CATEGORY_INSUFFICIENT_BALANCE,
            $response->status() === 404 => GreplioAiException::CATEGORY_MODEL_NOT_FOUND,
            $response->status() === 400 => GreplioAiException::CATEGORY_BAD_REQUEST,
            $response->status() >= 500 => GreplioAiException::CATEGORY_SERVER_ERROR,
            default => GreplioAiException::CATEGORY_UNKNOWN,
        };

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $exception = new GreplioAiException(
            $category,
            'AI provider request failed.',
        );
        $this->logFailure($task, $model, $protocol, $startedAt, $exception, $json, $response);

        return $exception;
    }

    private function logSuccess(GreplioAiResult $result): void
    {
        Log::info('greplio.ai_router.run', [
            'task' => $result->task,
            'provider' => $result->provider,
            'model' => $result->model,
            'protocol' => $result->protocol,
            'success' => true,
            'failure_category' => null,
            'latency_ms' => (int) round($result->latencyMs ?? 0),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'request_id' => $result->requestId,
            'estimated_cost_usd' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $responseJson
     */
    private function logFailure(string $task, string $model, string $protocol, float $startedAt, GreplioAiException $exception, array $responseJson = [], ?Response $response = null): void
    {
        Log::warning('greplio.ai_router.run', [
            'task' => $task,
            'provider' => $this->providerSlug(),
            'model' => $model,
            'protocol' => $protocol,
            'success' => false,
            'failure_category' => $exception->errorCategory,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'input_tokens' => null,
            'output_tokens' => null,
            'request_id' => $response?->header('x-request-id'),
            'estimated_cost_usd' => null,
            'http_status' => $response?->status(),
            'provider_error_code' => data_get($responseJson, 'error.code'),
            'provider_error_message' => Str::limit((string) data_get($responseJson, 'error.message'), 300),
            'provider_status' => data_get($responseJson, 'status'),
            'incomplete_details' => data_get($responseJson, 'incomplete_details'),
        ]);
    }
}
