<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiProviderRouter
{
    public function __construct(private readonly AiPricing $pricing) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $options
     */
    public function run(string $provider, ?string $model, array $input, array $options = []): AiProviderResult
    {
        $config = (array) config("services.ai_brain.providers.{$provider}", []);
        $context = app(AiRunContext::class);
        $composition = $context->composition();
        $prompt = isset($composition['prompt_id']) ? AiBrainPrompt::query()->find($composition['prompt_id']) : null;
        $requested = trim((string) ($model ?: ($config['model'] ?? '')));

        // The last gate before anything leaves the server, whatever the caller resolved.
        if (! app(AiProviderPolicy::class)->allows($provider, $requested, $prompt)) {
            throw new AiBrainException('provider_not_approved', "'{$provider}/{$requested}' is not approved by the owner's AI routing policy. Nothing was sent.");
        }
        $apiKey = trim((string) ($config['api_key'] ?? ''));

        if ($apiKey === '') {
            throw new AiBrainException('not_configured', "AI provider '{$provider}' is not configured.");
        }

        $model = $requested;

        if ($model === '') {
            throw new AiBrainException('not_configured', "AI model for provider '{$provider}' is not configured.");
        }

        $protocol = (string) ($config['protocol'] ?? 'responses');
        $nativeJsonSchema = (bool) ($config['native_json_schema'] ?? true);
        $structuredOverride = is_array($options['schema'] ?? null)
            && empty($options['tools'])
            && filled($config['structured_protocol'] ?? null);

        if ($structuredOverride) {
            $protocol = (string) $config['structured_protocol'];
            $nativeJsonSchema = false;
        }

        if (! array_key_exists('thinking', $options) && isset($composition['task'])) {
            $options['thinking'] = data_get($prompt?->model_settings, 'thinking') ?: AiTaskRegistry::thinkingFor($composition['task']);
        }
        $options['thinking'] = $this->resolveThinking($options, $config);
        if ($options['thinking'] === 'disabled') {
            unset($options['reasoning_effort']);
        }
        $payload = $this->payload(
            $provider,
            $model,
            $protocol,
            $input,
            $options,
            $nativeJsonSchema,
            (string) ($config['chat_max_tokens_parameter'] ?? 'max_tokens'),
            (bool) ($config['chat_supports_temperature'] ?? true),
        );
        $startedAt = microtime(true);
        $attempt = $context->requested($provider, $model, array_filter([
            'protocol' => $protocol,
            'max_output_tokens' => $options['max_output_tokens'] ?? null,
            'reasoning_effort' => $options['reasoning_effort'] ?? null,
            'thinking' => $options['thinking'],
            'output_schema_checksum' => is_array($options['schema'] ?? null) ? AiBrainPrompt::checksumFor($options['schema']) : null,
        ], fn (mixed $value): bool => $value !== null));

        try {
            $result = $this->send($provider, $model, $protocol, $config, $apiKey, $payload, $options, $startedAt);
        } catch (AiBrainException $exception) {
            // Usage is not reported for a failed request, so none is recorded.
            $context->finished($attempt, ['outcome' => 'failed', 'error_category' => $exception->category, 'error_message' => mb_substr($exception->getMessage(), 0, 500), 'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)]);

            throw $exception;
        }
        $context->finished($attempt, [
            'outcome' => 'answered',
            'returned_model' => $result->returnedModel,
            'request_id' => $result->requestId,
            'finish_reason' => $result->finishReason,
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
        ]);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     */
    private function send(string $provider, string $model, string $protocol, array $config, string $apiKey, array $payload, array $options, float $startedAt): AiProviderResult
    {
        // An empty balance does not fix itself: stop calling for an hour instead of retrying every task.
        if (Cache::has('ai-provider-out-of-credit:'.$provider)) {
            throw new AiBrainException('insufficient_credit', 'The AI provider has no credit. This task was deferred without a request.', httpStatus: 402);
        }

        try {
            $response = Http::baseUrl(rtrim($provider === AiProviderPolicy::PROVIDER ? AiProviderPolicy::BASE_URL : (string) ($config['base_url'] ?? ''), '/'))
                ->withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->timeout(max(1, (int) ($options['timeout'] ?? 60)))
                ->connectTimeout(5)
                ->post($protocol === 'chat_completions' ? '/chat/completions' : '/responses', $payload);
        } catch (ConnectionException $exception) {
            throw new AiBrainException('network_error', 'AI provider is unavailable.', $exception);
        } catch (Throwable $exception) {
            throw new AiBrainException('unknown_error', 'AI provider request failed.', $exception);
        }

        if ($response->failed()) {
            $providerMessage = data_get($response->json(), 'error.message');
            $outOfCredit = $response->status() === 402
                || ($response->status() === 429 && preg_match('/no credits|insufficient[ _](quota|balance|credit)/i', (string) $providerMessage.' '.data_get($response->json(), 'error.code')) === 1);
            if ($outOfCredit) {
                Cache::put('ai-provider-out-of-credit:'.$provider, true, now()->addHour());
            }
            throw new AiBrainException(
                $outOfCredit ? 'insufficient_credit' : ($response->status() === 429 ? 'rate_limit' : 'provider_error'),
                'AI provider request failed with HTTP '.$response->status()
                    .(is_string($providerMessage) && $providerMessage !== ''
                        ? ': '.mb_substr($providerMessage, 0, 300)
                        : '.'),
                httpStatus: $response->status(),
            );
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new AiBrainException('invalid_response', 'AI provider returned an invalid response.');
        }

        $content = $this->extractContent($json, $protocol);
        $schema = is_array($options['schema'] ?? null) ? $options['schema'] : null;

        if ($content === '') {
            $finishReason = (string) data_get($json, 'choices.0.finish_reason', data_get($json, 'status', 'unknown'));
            $inputTokens = $this->integerAt($json, ['usage', 'input_tokens'])
                ?? $this->integerAt($json, ['usage', 'prompt_tokens']);
            $outputTokens = $this->integerAt($json, ['usage', 'output_tokens'])
                ?? $this->integerAt($json, ['usage', 'completion_tokens']);
            throw new AiBrainException(
                'empty_response',
                "AI provider returned an empty response (finish={$finishReason}, input_tokens=".($inputTokens ?? 'unknown').', output_tokens='.($outputTokens ?? 'unknown').').',
            );
        }

        $structured = null;

        if ($schema !== null) {
            $decoded = json_decode($this->jsonEnvelope($content), true);

            $schemaMismatch = is_array($decoded) ? $this->schemaMismatch($decoded, $schema) : 'The response is not a JSON object.';

            if (! is_array($decoded) || $schemaMismatch !== null) {
                $finishReason = (string) data_get($json, 'choices.0.finish_reason', data_get($json, 'status', 'unknown'));
                $inputTokens = $this->integerAt($json, ['usage', 'input_tokens'])
                    ?? $this->integerAt($json, ['usage', 'prompt_tokens']);
                $outputTokens = $this->integerAt($json, ['usage', 'output_tokens'])
                    ?? $this->integerAt($json, ['usage', 'completion_tokens']);
                throw new AiBrainException(
                    'invalid_response',
                    'AI response did not match the required schema'.($schemaMismatch ? ": {$schemaMismatch}" : '.')
                        ." (finish={$finishReason}, content_chars=".strlen($content).', input_tokens='.($inputTokens ?? 'unknown').', output_tokens='.($outputTokens ?? 'unknown').').',
                );
            }

            $structured = $decoded;
        }

        $inputTokens = $this->integerAt($json, ['usage', 'input_tokens'])
            ?? $this->integerAt($json, ['usage', 'prompt_tokens']);
        $outputTokens = $this->integerAt($json, ['usage', 'output_tokens'])
            ?? $this->integerAt($json, ['usage', 'completion_tokens']);
        $cacheHitTokens = $this->integerAt($json, ['usage', 'prompt_cache_hit_tokens']);
        $cacheMissTokens = $this->integerAt($json, ['usage', 'prompt_cache_miss_tokens']);
        $reasoningTokens = $this->integerAt($json, ['usage', 'completion_tokens_details', 'reasoning_tokens']);
        $finishReason = data_get($json, 'choices.0.finish_reason', data_get($json, 'status'));
        $estimatedCost = $this->pricing->calculateCost($provider, $model, [
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'cache_hit_tokens' => $cacheHitTokens,
            'cache_miss_tokens' => $cacheMissTokens,
        ]);
        [$citations, $searchCallCount] = $this->grounding($json);

        return new AiProviderResult(
            provider: $provider,
            model: $model,
            protocol: $protocol,
            content: $content,
            structured: $structured,
            citations: $citations,
            searchCallCount: $searchCallCount,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            durationMs: (int) round((microtime(true) - $startedAt) * 1000),
            estimatedCost: $estimatedCost,
            requestId: $response->header('x-request-id') ?: (is_string($json['id'] ?? null) ? $json['id'] : null),
            promptCacheHitTokens: $cacheHitTokens,
            promptCacheMissTokens: $cacheMissTokens,
            reasoningTokens: $reasoningTokens,
            finishReason: is_string($finishReason) ? $finishReason : null,
            pricingVersion: $this->pricing->pricingVersion($provider, $model),
            returnedModel: is_string($json['model'] ?? null) ? $json['model'] : null,
        );
    }

    private function jsonEnvelope(string $content): string
    {
        $content = trim($content);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $content, $matches) === 1) {
            $content = trim($matches[1]);
        }

        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start !== false && $end !== false && $end > $start) {
            return substr($content, $start, $end - $start + 1);
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function payload(
        string $provider,
        string $model,
        string $protocol,
        array $input,
        array $options,
        bool $nativeJsonSchema,
        string $chatMaxTokensParameter,
        bool $chatSupportsTemperature,
    ): array {
        if ($protocol === 'chat_completions') {
            $payload = [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => (string) ($input['instructions'] ?? '')],
                    ['role' => 'user', 'content' => empty($input['images']) ? (string) ($input['prompt'] ?? '') : [
                        ['type' => 'text', 'text' => (string) ($input['prompt'] ?? '')],
                        ...array_map(fn (string $url): array => ['type' => 'image_url', 'image_url' => ['url' => $url]], array_values($input['images'])),
                    ]],
                ],
            ];

            if ($chatSupportsTemperature) {
                $payload['temperature'] = 0.2;
            }

            if ($provider === 'deepseek') {
                if (($options['thinking'] ?? null) === 'enabled') {
                    $payload['thinking'] = ['type' => 'enabled'];
                } elseif (($options['thinking'] ?? null) === 'disabled') {
                    $payload['thinking'] = ['type' => 'disabled'];
                }

                if (filled($options['reasoning_effort'] ?? null)) {
                    $payload['reasoning_effort'] = (string) $options['reasoning_effort'];
                }
            }

            if (is_array($options['schema'] ?? null)) {
                $payload['response_format'] = $nativeJsonSchema
                    ? [
                        'type' => 'json_schema',
                        'json_schema' => [
                            'name' => (string) ($options['schema_name'] ?? 'ai_brain_output'),
                            'strict' => true,
                            'schema' => $options['schema'],
                        ],
                    ]
                    : ['type' => 'json_object'];

                if (! $nativeJsonSchema) {
                    $payload['messages'][0]['content'] .= "\n\nReturn JSON matching this schema:\n".json_encode($options['schema'], JSON_THROW_ON_ERROR);
                }
            }

            if (isset($options['max_output_tokens'])) {
                $payload[$chatMaxTokensParameter] = (int) $options['max_output_tokens'];
            }

            return $payload;
        }

        $payload = [
            'model' => $model,
            'instructions' => (string) ($input['instructions'] ?? ''),
            'input' => (string) ($input['prompt'] ?? ''),
            'store' => false,
        ];

        if (! empty($input['images'])) {
            $payload['input'] = [['role' => 'user', 'content' => [
                ['type' => 'input_text', 'text' => (string) ($input['prompt'] ?? '')],
                ...array_map(fn (string $url): array => ['type' => 'input_image', 'image_url' => $url], array_values($input['images'])),
            ]]];
        }

        if (is_array($options['schema'] ?? null)) {
            $payload['text'] = $nativeJsonSchema
                ? [
                    'format' => [
                        'type' => 'json_schema',
                        'name' => (string) ($options['schema_name'] ?? 'ai_brain_output'),
                        'strict' => true,
                        'schema' => $options['schema'],
                    ],
                ]
                : ['format' => ['type' => 'json_object']];

            if (! $nativeJsonSchema) {
                $payload['input'] .= "\n\nReturn JSON matching this schema:\n".json_encode($options['schema'], JSON_THROW_ON_ERROR);
            }
        }

        if (is_array($options['tools'] ?? null) && $options['tools'] !== []) {
            $payload['tools'] = array_values($options['tools']);
            $payload['tool_choice'] = 'required';
            $payload['include'] = ['web_search_call.action.sources'];
            $payload['max_tool_calls'] = max(1, (int) ($options['max_tool_calls'] ?? 4));
        }

        if (isset($options['max_output_tokens'])) {
            $payload['max_output_tokens'] = (int) $options['max_output_tokens'];
        }

        if (filled($options['reasoning_effort'] ?? null)) {
            $payload['reasoning'] = ['effort' => (string) $options['reasoning_effort']];
        }

        return $payload;
    }

    /**
     * Resolve the thinking mode for a request. Callers may explicitly pass
     * `thinking` (enabled/disabled) or `reasoning_effort` (none disables
     * thinking); otherwise the provider default is used.
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $config
     */
    private function resolveThinking(array $options, array $config): ?string
    {
        if (array_key_exists('thinking', $options)) {
            $value = $options['thinking'];

            if ($value === true || $value === 'enabled') {
                return 'enabled';
            }

            if ($value === false || $value === 'disabled' || $value === 'none') {
                return 'disabled';
            }
        }

        if (($options['reasoning_effort'] ?? null) === 'none') {
            return 'disabled';
        }

        return ($config['thinking_default_enabled'] ?? true) ? 'enabled' : 'disabled';
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function extractContent(array $json, string $protocol): string
    {
        if ($protocol === 'chat_completions') {
            $content = data_get($json, 'choices.0.message.content');

            return is_string($content) ? trim($content) : '';
        }

        if (is_string($json['output_text'] ?? null)) {
            return trim($json['output_text']);
        }

        foreach ((array) ($json['output'] ?? []) as $item) {
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (in_array($part['type'] ?? null, ['output_text', 'text'], true) && is_string($part['text'] ?? null)) {
                    return trim($part['text']);
                }
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array{0: array<int, array{id: string, url: string, title: ?string}>, 1: int}
     */
    private function grounding(array $json): array
    {
        $citations = [];
        $searchCalls = 0;

        foreach ((array) ($json['output'] ?? []) as $item) {
            if (($item['type'] ?? null) === 'web_search_call') {
                $searchCalls++;

                foreach ((array) data_get($item, 'action.sources', []) as $source) {
                    if (is_array($source) && filter_var($source['url'] ?? null, FILTER_VALIDATE_URL)) {
                        $citations[] = [
                            'id' => 's'.(count($citations) + 1),
                            'url' => (string) $source['url'],
                            'title' => is_string($source['title'] ?? null) ? $source['title'] : null,
                        ];
                    }
                }
            }

            foreach ((array) ($item['content'] ?? []) as $part) {
                foreach ((array) ($part['annotations'] ?? []) as $annotation) {
                    if (($annotation['type'] ?? null) !== 'url_citation' || ! filter_var($annotation['url'] ?? null, FILTER_VALIDATE_URL)) {
                        continue;
                    }

                    $citations[] = [
                        'id' => 's'.(count($citations) + 1),
                        'url' => (string) $annotation['url'],
                        'title' => is_string($annotation['title'] ?? null) ? $annotation['title'] : null,
                    ];
                }
            }
        }

        $citations = collect($citations)
            ->groupBy('url')
            ->map(function ($matches, string $url): array {
                $titled = $matches->first(fn (array $match): bool => filled($match['title'] ?? null));

                return [
                    'id' => (string) ($titled['id'] ?? 's1'),
                    'url' => $url,
                    'title' => $titled['title'] ?? null,
                ];
            })
            ->values()
            ->all();

        foreach ($citations as $index => $citation) {
            $citations[$index]['id'] = 's'.($index + 1);
        }

        return [$citations, $searchCalls];
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<int, string>  $path
     */
    private function integerAt(array $json, array $path): ?int
    {
        $value = data_get($json, implode('.', $path));

        return is_numeric($value) ? (int) $value : null;
    }

    private function matchesSchema(mixed $value, array $schema): bool
    {
        return $this->schemaMismatch($value, $schema) === null;
    }

    private function schemaMismatch(mixed $value, array $schema, string $path = '$'): ?string
    {
        $type = $schema['type'] ?? null;

        if (is_array($type)) {
            foreach ($type as $candidateType) {
                if ($this->schemaMismatch($value, ['type' => $candidateType] + $schema, $path) === null) {
                    return null;
                }
            }

            return "{$path} does not match any allowed type";
        }

        if ($type === 'object') {
            if (! is_array($value) || array_is_list($value)) {
                return "{$path} must be an object";
            }

            foreach ((array) ($schema['required'] ?? []) as $key) {
                if (! array_key_exists($key, $value)) {
                    return "{$path}.{$key} is required";
                }
            }

            foreach ((array) ($schema['properties'] ?? []) as $key => $property) {
                if (array_key_exists($key, $value)) {
                    $mismatch = $this->schemaMismatch($value[$key], (array) $property, "{$path}.{$key}");

                    if ($mismatch !== null) {
                        return $mismatch;
                    }
                }
            }

            return null;
        }

        if ($type === 'array') {
            if (! is_array($value) || ! array_is_list($value)) {
                return "{$path} must be an array";
            }

            if (is_array($schema['items'] ?? null)) {
                foreach ($value as $index => $item) {
                    $mismatch = $this->schemaMismatch($item, $schema['items'], "{$path}[{$index}]");

                    if ($mismatch !== null) {
                        return $mismatch;
                    }
                }
            }

            return null;
        }

        $matchesType = match ($type) {
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'null' => $value === null,
            default => true,
        };

        if (! $matchesType) {
            return "{$path} must be {$type}";
        }

        if (is_array($schema['enum'] ?? null) && ! in_array($value, $schema['enum'], true)) {
            $shown = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return "{$path} is not an allowed value".(is_string($shown) ? " (got '{$shown}')" : '');
        }

        return null;
    }
}
