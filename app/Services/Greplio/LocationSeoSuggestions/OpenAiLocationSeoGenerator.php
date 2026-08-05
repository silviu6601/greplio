<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OpenAiLocationSeoGenerator implements LocationSeoAiGeneratorInterface
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $input): array
    {
        return $this->generateFromInput($this->compactInput($input));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function liveCheck(): array
    {
        return $this->generateFromInput([
            'location' => [
                'name' => 'Demo Local Business',
                'city' => 'Austin',
                'state' => 'TX',
                'country' => 'US',
            ],
            'profile' => [
                'categories' => ['Local service business'],
            ],
            'post_cadence' => [
                'days_since_latest_post' => 30,
            ],
            'latest_posts' => [],
            'review_topics' => [
                'positive_topics' => ['helpful service'],
                'low_rating_issues' => [],
            ],
            'growth_plan' => [
                'planned_services' => [],
                'planned_products' => [],
                'planned_offers' => [],
                'planned_events' => [],
            ],
            'events' => [],
            'generation_request' => [
                'max_suggestions' => 1,
                'prioritize_ready_to_copy_post_packages' => true,
            ],
            'safety' => [
                'no_google_auto_posting' => true,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    private function generateFromInput(array $input): array
    {
        $apiKey = $this->apiKey();
        $model = $this->model();
        $startedAt = microtime(true);

        if (blank($apiKey)) {
            throw new \RuntimeException('OpenAI API key is not configured.');
        }

        if (blank($model)) {
            throw new \RuntimeException('OpenAI model is not configured.');
        }

        $response = $this->postWithRetry([
            'model' => $model,
            'input' => [[
                'role' => 'system',
                'content' => <<<'PROMPT'
Return only JSON matching the schema. Generate 3-5 suggestions unless the input asks for fewer. Each suggestion must include ready-to-copy Google Business Profile post text. Use only grounded location, category, review topic, seasonal, event, and growth-plan facts. Do not invent offers, discounts, products, services, events, awards, partnerships, or claims. If an offer/event is not in Growth Plan or a source event, phrase it conditionally. Greplio does not post automatically.
PROMPT,
            ], [
                'role' => 'user',
                'content' => json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]],
            'text' => [
                'format' => $this->responseFormatSchema(),
            ],
            'max_output_tokens' => $this->maxOutputTokens(),
            'reasoning' => [
                'effort' => $this->reasoningEffort(),
            ],
        ]);

        if ($response->failed()) {
            $this->logGeneration($input, $model, $startedAt, false, $this->reasonForResponse($response), $this->diagnostics($response));

            throw new OpenAiLocationSeoException($this->reasonForResponse($response), $this->diagnostics($response));
        }

        $diagnostics = $this->diagnostics($response);
        $reason = $this->incompleteOrRefusalReason($response);

        if ($reason !== null) {
            $this->logGeneration($input, $model, $startedAt, false, $reason, $diagnostics);

            throw new OpenAiLocationSeoException($reason, $diagnostics);
        }

        $text = $this->extractText($response->json());
        $diagnostics['text_length'] = strlen($text);
        $diagnostics['output_text_present'] = filled($text);

        if (blank($text)) {
            $this->logGeneration($input, $model, $startedAt, false, 'openai_empty_response', $diagnostics);

            throw new OpenAiLocationSeoException('openai_empty_response', $diagnostics);
        }

        $decoded = json_decode($text, true);

        if (! is_array($decoded)) {
            $diagnostics['json_parse_error_code'] = json_last_error();
            $diagnostics['json_parse_error_category'] = $this->jsonErrorCategory(json_last_error());
            $diagnostics['starts_with'] = Str::of($text)->substr(0, 5)->toString();
            $diagnostics['ends_with'] = Str::of($text)->substr(-5)->toString();
            $this->logGeneration($input, $model, $startedAt, false, 'openai_invalid_json', $diagnostics);

            throw new OpenAiLocationSeoException('openai_invalid_json', $diagnostics);
        }

        $suggestions = (array) ($decoded['suggestions'] ?? []);

        if ($suggestions === []) {
            $this->logGeneration($input, $model, $startedAt, false, 'openai_empty_response', $diagnostics);

            throw new OpenAiLocationSeoException('openai_empty_response', $diagnostics);
        }

        $this->logGeneration($input, $model, $startedAt, true, null, $diagnostics);

        return $suggestions;
    }

    public function apiKey(): string
    {
        return (string) config('services.greplio.openai_api_key');
    }

    public function model(): string
    {
        return (string) (config('services.greplio.location_seo_model') ?: config('services.greplio.greplio_openai_model'));
    }

    public function baseUrl(): string
    {
        return (string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1');
    }

    public function timeout(): int
    {
        return max(10, min(45, (int) config('services.greplio.location_seo_openai_timeout', 45)));
    }

    public function connectTimeout(): int
    {
        return max(2, min(5, (int) config('services.greplio.location_seo_openai_connect_timeout', 5)));
    }

    public function retries(): int
    {
        return max(0, min(1, (int) config('services.greplio.location_seo_openai_retries', 1)));
    }

    public function maxOutputTokens(): ?int
    {
        $value = config('services.greplio.location_seo_openai_max_output_tokens');

        if ($value === null || $value === '' || $value === false) {
            return 3200;
        }

        return max(1200, (int) $value);
    }

    public function reasoningEffort(): string
    {
        $effort = (string) config('services.greplio.location_seo_openai_reasoning_effort', 'low');

        return in_array($effort, ['minimal', 'low', 'medium'], true) ? $effort : 'low';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postWithRetry(array $payload): Response
    {
        $attempts = $this->retries() + 1;
        $lastResponse = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::baseUrl($this->baseUrl())
                    ->withToken($this->apiKey())
                    ->acceptJson()
                    ->asJson()
                    ->timeout($this->timeout())
                    ->connectTimeout($this->connectTimeout())
                    ->post('/responses', $payload);
            } catch (ConnectionException $exception) {
                if ($attempt >= $attempts) {
                    throw new OpenAiLocationSeoException($this->reasonForConnectionException($exception));
                }

                continue;
            }

            if (! $response->serverError() || $attempt >= $attempts) {
                return $response;
            }

            $lastResponse = $response;
        }

        return $lastResponse ?? throw new OpenAiLocationSeoException('openai_unknown_error');
    }

    private function reasonForConnectionException(ConnectionException $exception): string
    {
        return Str::of($exception->getMessage())->lower()->contains(['timed out', 'timeout', 'curl error 28'])
            ? 'openai_timeout'
            : 'openai_network_error';
    }

    private function reasonForStatus(int $status): string
    {
        return match (true) {
            $status === 400 => 'openai_400_bad_request',
            $status === 401 => 'openai_401_auth',
            $status === 403 => 'openai_403_forbidden',
            $status === 404 => 'openai_404_model_not_found',
            $status === 429 => 'openai_429_rate_limit',
            $status >= 500 => 'openai_5xx',
            default => 'openai_unknown_error',
        };
    }

    private function reasonForResponse(Response $response): string
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if ($response->status() === 429 && data_get($json, 'error.code') === 'insufficient_quota') {
            return 'openai_insufficient_quota';
        }

        return $this->reasonForStatus($response->status());
    }

    /**
     * @return array<string, mixed>
     */
    private function responseFormatSchema(): array
    {
        $string = ['type' => 'string'];
        $nullableString = ['type' => ['string', 'null']];
        $stringArray = ['type' => 'array', 'items' => $string];

        $suggestion = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'type',
                'priority',
                'title',
                'summary',
                'suggested_post_title',
                'suggested_post_text',
                'suggested_post_short_text',
                'suggested_article_text',
                'suggested_photo_brief',
                'suggested_alt_text',
                'suggested_keywords',
                'suggested_hashtags',
                'suggested_cta',
                'suggested_timing',
                'suggested_posting_date',
                'suggested_posting_time',
                'reason',
                'evidence',
                'seo_score',
                'seo_notes',
                'compliance_warnings',
                'source_event_title',
                'source_event_date',
                'source_domain',
            ],
            'properties' => [
                'type' => ['type' => 'string', 'enum' => ['google_post', 'photo', 'article', 'offer', 'event', 'product_service', 'profile_optimization', 'review_driven_content', 'seasonal_content', 'local_event_content']],
                'priority' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'critical']],
                'title' => $string,
                'summary' => $string,
                'suggested_post_title' => $string,
                'suggested_post_text' => $string,
                'suggested_post_short_text' => $string,
                'suggested_article_text' => $nullableString,
                'suggested_photo_brief' => $string,
                'suggested_alt_text' => $nullableString,
                'suggested_keywords' => $stringArray,
                'suggested_hashtags' => $stringArray,
                'suggested_cta' => $string,
                'suggested_timing' => $string,
                'suggested_posting_date' => $nullableString,
                'suggested_posting_time' => $nullableString,
                'reason' => $string,
                'evidence' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['source', 'detail'],
                        'properties' => [
                            'source' => ['type' => 'string', 'enum' => ['business_profile', 'review_topics', 'local_event', 'seasonal_calendar', 'growth_plan', 'post_cadence', 'profile_completeness']],
                            'detail' => $string,
                        ],
                    ],
                ],
                'seo_score' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                'seo_notes' => $stringArray,
                'compliance_warnings' => $stringArray,
                'source_event_title' => $nullableString,
                'source_event_date' => $nullableString,
                'source_domain' => $nullableString,
            ],
        ];

        return [
            'type' => 'json_schema',
            'name' => 'location_seo_suggestions',
            'strict' => true,
            'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['suggestions'],
                'properties' => [
                    'suggestions' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => 5,
                        'items' => $suggestion,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function extractText(array $json): string
    {
        $candidates = [
            data_get($json, 'output_text'),
            data_get($json, 'output.0.content.0.text'),
            data_get($json, 'output.0.content.0.text.value'),
            data_get($json, 'output.0.message.content'),
            data_get($json, 'message.content'),
            data_get($json, 'choices.0.message.content'),
            data_get($json, 'choices.0.text'),
        ];

        foreach ((array) data_get($json, 'output', []) as $outputItem) {
            if (is_array($outputItem)) {
                $candidates[] = data_get($outputItem, 'message.content');

                foreach ((array) data_get($outputItem, 'content', []) as $contentItem) {
                    if (is_array($contentItem)) {
                        $candidates[] = data_get($contentItem, 'text');
                        $candidates[] = data_get($contentItem, 'text.value');
                        $candidates[] = data_get($contentItem, 'value');
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && filled($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    private function incompleteOrRefusalReason(Response $response): ?string
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $diagnostics = $this->diagnostics($response);

        if (($diagnostics['refusal_present'] ?? false) === true) {
            return 'openai_refusal';
        }

        if (($diagnostics['response_status'] ?? null) === 'incomplete') {
            return match ($diagnostics['incomplete_reason'] ?? null) {
                'max_output_tokens' => 'openai_incomplete_max_output_tokens',
                'content_filter' => 'openai_incomplete_content_filter',
                default => 'openai_incomplete',
            };
        }

        if (filled(data_get($json, 'incomplete_details.reason'))) {
            return match ((string) data_get($json, 'incomplete_details.reason')) {
                'max_output_tokens' => 'openai_incomplete_max_output_tokens',
                'content_filter' => 'openai_incomplete_content_filter',
                default => 'openai_incomplete',
            };
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function diagnostics(Response $response): array
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $output = (array) data_get($json, 'output', []);
        $contentTypes = [];
        $contentCount = 0;
        $refusalPresent = false;

        foreach ($output as $outputItem) {
            if (! is_array($outputItem)) {
                continue;
            }

            foreach ((array) data_get($outputItem, 'content', []) as $contentItem) {
                if (! is_array($contentItem)) {
                    continue;
                }

                $contentCount++;
                $type = (string) data_get($contentItem, 'type', 'unknown');
                $contentTypes[] = $type;

                if ($type === 'refusal' || filled(data_get($contentItem, 'refusal'))) {
                    $refusalPresent = true;
                }
            }
        }

        return [
            'http_status' => $response->status(),
            'response_status' => data_get($json, 'status'),
            'output_item_count' => count($output),
            'content_item_count' => $contentCount,
            'content_types' => array_values(array_unique(array_filter($contentTypes))),
            'finish_reason' => data_get($json, 'choices.0.finish_reason'),
            'incomplete_reason' => data_get($json, 'incomplete_details.reason'),
            'refusal_present' => $refusalPresent || filled(data_get($json, 'refusal')),
            'output_text_present' => filled(data_get($json, 'output_text')),
            'text_length' => strlen($this->extractText(is_array($json) ? $json : [])),
            'max_output_tokens_sent' => $this->maxOutputTokens(),
            'reasoning_effort' => $this->reasoningEffort(),
            'request_suggestion_limit' => 5,
            'token_usage' => [
                'input_tokens' => $this->integerOrNull(data_get($json, 'usage.input_tokens') ?? data_get($json, 'usage.prompt_tokens')),
                'output_tokens' => $this->integerOrNull(data_get($json, 'usage.output_tokens') ?? data_get($json, 'usage.completion_tokens')),
                'total_tokens' => $this->integerOrNull(data_get($json, 'usage.total_tokens')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $diagnostics
     */
    private function logGeneration(array $input, string $model, float $startedAt, bool $success, ?string $failureReason, array $diagnostics): void
    {
        $context = [
            'feature' => 'location_seo_suggestions',
            'provider' => 'openai',
            'model' => $model,
            'tenant_id' => data_get($input, 'tenant_id'),
            'location_id' => data_get($input, 'location.id'),
            'max_output_tokens' => $this->maxOutputTokens(),
            'reasoning_effort' => $this->reasoningEffort(),
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => $success,
            'failure_reason' => $failureReason,
            'token_usage' => $diagnostics['token_usage'] ?? null,
        ];

        if ($success) {
            Log::info('AI location SEO suggestions generated.', $context);

            return;
        }

        Log::warning('AI location SEO suggestion generation failed.', $context);
    }

    private function integerOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function jsonErrorCategory(int $error): string
    {
        return match ($error) {
            JSON_ERROR_DEPTH => 'depth',
            JSON_ERROR_STATE_MISMATCH => 'state_mismatch',
            JSON_ERROR_CTRL_CHAR => 'control_character',
            JSON_ERROR_SYNTAX => 'syntax',
            JSON_ERROR_UTF8 => 'utf8',
            default => 'unknown',
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function compactInput(array $input): array
    {
        $events = collect((array) data_get($input, 'events', []));
        $seasonalEvents = $events->where('source_type', 'seasonal_calendar')->take(5)->values();
        $localEvents = $events->where('source_type', 'local_event_search')->take(5)->values();
        $positiveTopics = collect((array) data_get($input, 'review_topics.positive_topics', []));
        $lowRatingIssues = collect((array) data_get($input, 'review_topics.low_rating_issues', []));
        $latestPosts = collect((array) data_get($input, 'latest_posts', []));
        $growthPlan = (array) data_get($input, 'growth_plan', []);

        return [
            'tenant_id' => data_get($input, 'tenant_id'),
            'location' => data_get($input, 'location'),
            'profile' => data_get($input, 'profile'),
            'post_cadence' => data_get($input, 'post_cadence'),
            'latest_posts' => $latestPosts
                ->take(3)
                ->map(fn (array $post): array => [
                    'post_text_preview' => Str::of((string) ($post['post_text_preview'] ?? ''))->limit(160, '')->toString(),
                    'post_date' => $post['post_date'] ?? null,
                    'post_type' => $post['post_type'] ?? null,
                    'image_count' => $post['image_count'] ?? null,
                ])
                ->values()
                ->all(),
            'review_topics' => [
                'positive_topics' => $positiveTopics->map(fn (mixed $topic): string => Str::of((string) $topic)->limit(160, '')->toString())->take(8)->values()->all(),
                'low_rating_issues' => $lowRatingIssues->map(fn (mixed $topic): string => Str::of((string) $topic)->limit(160, '')->toString())->take(8)->values()->all(),
                'additional_review_topics_count' => max(0, $positiveTopics->count() + $lowRatingIssues->count() - 16),
            ],
            'growth_plan' => [
                'planned_services' => collect((array) ($growthPlan['planned_services'] ?? []))->take(5)->values()->all(),
                'planned_products' => collect((array) ($growthPlan['planned_products'] ?? []))->take(5)->values()->all(),
                'planned_offers' => collect((array) ($growthPlan['planned_offers'] ?? []))->take(5)->values()->all(),
                'planned_events' => collect((array) ($growthPlan['planned_events'] ?? []))->take(5)->values()->all(),
                'notes' => Str::of((string) ($growthPlan['notes'] ?? ''))->limit(160, '')->toString(),
            ],
            'events' => $localEvents->concat($seasonalEvents)
                ->map(fn (array $event): array => [
                    'source_type' => $event['source_type'] ?? null,
                    'title' => Str::of((string) ($event['title'] ?? ''))->limit(160, '')->toString(),
                    'summary' => Str::of((string) ($event['summary'] ?? ''))->limit(160, '')->toString(),
                    'event_date' => $event['event_date'] ?? null,
                    'source_domain' => $event['source_domain'] ?? null,
                    'relevance_score' => $event['relevance_score'] ?? null,
                    'confidence_score' => $event['confidence_score'] ?? null,
                ])
                ->values()
                ->all(),
            'input_caps' => [
                'max_latest_posts' => 3,
                'max_review_topics' => 8,
                'max_local_event_opportunities' => 5,
                'max_seasonal_opportunities' => 5,
                'max_suggestions_requested' => 5,
                'additional_events_count' => max(0, $events->count() - $localEvents->count() - $seasonalEvents->count()),
            ],
            'generation_request' => [
                'max_suggestions' => 5,
                'prioritize_ready_to_copy_post_packages' => true,
            ],
            'safety' => data_get($input, 'safety'),
        ];
    }
}
