<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class OpenAiLocationSeoGenerator implements LocationSeoAiGeneratorInterface
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $input): array
    {
        $apiKey = $this->apiKey();
        $model = $this->model();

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
You are a local SEO strategist and copywriter for Google Business Profile growth.
Return JSON only with a top-level "suggestions" array.
For every suggestion with type google_post, seasonal_content, local_event_content, review_driven_content, offer, event, or product_service, include a complete ready-to-copy post package:
suggested_post_title, suggested_post_text, suggested_post_short_text, suggested_article_text when useful, suggested_photo_brief, suggested_alt_text, suggested_cta, suggested_local_keywords, suggested_hashtags, suggested_posting_date, suggested_posting_time, seo_score, seo_notes, compliance_warnings, reason, evidence.
Use natural human wording, location-specific context, the business category, and 1-3 grounded local/business keywords. Do not keyword stuff.
Mention events only when the input includes a local_event_search event with title/date/domain. Mention seasons only when the input includes a seasonal_calendar opportunity.
Do not invent discounts, offers, events, services, products, guarantees, sponsorships, partnerships, or medical/legal/financial claims. If an offer/event/product/service is only conditional, say "If this is planned and approved..."
Never include "AI generated", internal prompts, raw provider data, profile image URLs, reviewer profile URLs/images, cookies, sessions, CSRF, tokens, API keys, or secrets.
Suggestions only; Greplio does not post to Google automatically.
PROMPT,
            ], [
                'role' => 'user',
                'content' => json_encode($this->compactInput($input), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]],
            'text' => [
                'format' => [
                    'type' => 'json_object',
                ],
            ],
            'max_output_tokens' => $this->maxOutputTokens(),
            'reasoning' => [
                'effort' => $this->reasoningEffort(),
            ],
        ]);

        if ($response->failed()) {
            throw new OpenAiLocationSeoException($this->reasonForStatus($response->status()));
        }

        $text = (string) data_get($response->json(), 'output.0.content.0.text', data_get($response->json(), 'output_text', ''));

        if (blank($text)) {
            throw new OpenAiLocationSeoException('openai_empty_response');
        }

        $decoded = json_decode($text, true);

        if (! is_array($decoded)) {
            throw new OpenAiLocationSeoException('openai_invalid_json');
        }

        $suggestions = (array) ($decoded['suggestions'] ?? []);

        if ($suggestions === []) {
            throw new OpenAiLocationSeoException('openai_empty_response');
        }

        return $suggestions;
    }

    public function apiKey(): string
    {
        return (string) config('services.greplio.openai_api_key');
    }

    public function model(): string
    {
        return (string) (config('services.greplio.location_seo_model') ?: config('services.greplio.openai_reply_model'));
    }

    public function baseUrl(): string
    {
        return (string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1');
    }

    public function timeout(): int
    {
        return max(10, (int) config('services.greplio.location_seo_openai_timeout', 60));
    }

    public function connectTimeout(): int
    {
        return max(2, (int) config('services.greplio.location_seo_openai_connect_timeout', 10));
    }

    public function retries(): int
    {
        return max(0, (int) config('services.greplio.location_seo_openai_retries', 1));
    }

    public function maxOutputTokens(): int
    {
        return max(500, min(8000, (int) config('services.greplio.location_seo_openai_max_output_tokens', 2500)));
    }

    public function reasoningEffort(): string
    {
        $effort = (string) config('services.greplio.location_seo_openai_reasoning_effort', 'low');

        return in_array($effort, ['minimal', 'low', 'medium', 'high'], true) ? $effort : 'low';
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

        return [
            'tenant_id' => data_get($input, 'tenant_id'),
            'location' => data_get($input, 'location'),
            'profile' => data_get($input, 'profile'),
            'post_cadence' => data_get($input, 'post_cadence'),
            'latest_posts' => $latestPosts->take(5)->values()->all(),
            'review_topics' => [
                'positive_topics' => $positiveTopics->take(10)->values()->all(),
                'low_rating_issues' => $lowRatingIssues->take(10)->values()->all(),
                'additional_review_topics_count' => max(0, $positiveTopics->count() + $lowRatingIssues->count() - 20),
            ],
            'growth_plan' => data_get($input, 'growth_plan'),
            'events' => $localEvents->concat($seasonalEvents)->values()->all(),
            'input_caps' => [
                'max_latest_posts' => 5,
                'max_review_topics' => 10,
                'max_local_event_opportunities' => 5,
                'max_seasonal_opportunities' => 5,
                'max_suggestions_requested' => 6,
                'additional_events_count' => max(0, $events->count() - $localEvents->count() - $seasonalEvents->count()),
            ],
            'generation_request' => [
                'max_suggestions' => 6,
                'prioritize_ready_to_copy_post_packages' => true,
            ],
            'safety' => data_get($input, 'safety'),
        ];
    }
}
