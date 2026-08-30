<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Grounded Google Business Profile post copy generator.
 *
 * Only approved/customer-supplied context (idea, growth-plan guardrails,
 * profile snapshot facts, brand voice, verified event facts) is used.
 * Never invents offers, prices, events, hours, or claims.
 */
class GooglePostTextGenerator
{
    public function __construct(
        private readonly GooglePostCopyContextBuilder $contextBuilder,
    ) {}

    /**
     * @return array{post_text: string, cta_type: ?string, cta_url: ?string, language_code: ?string}
     */
    public function generate(LocationSeoSuggestion $post): array
    {
        $startedAt = microtime(true);
        $context = $this->contextBuilder->build($post);

        $payload = [
            'model' => $this->model(),
            'input' => [
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            ],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => 'google_post',
                    'strict' => true,
                    'schema' => $this->responseSchema(),
                ],
            ],
            'max_output_tokens' => $this->maxOutputTokens(),
            'reasoning' => ['effort' => 'low'],
        ];

        $response = $this->postWithRetry($payload);
        $diagnostics = $this->diagnostics($response);

        if ($response->failed()) {
            $this->logGeneration($post, $startedAt, false, $this->reasonForResponse($response), $diagnostics);

            throw new RuntimeException('openai_'.$response->status());
        }

        $text = $this->extractText($response->json());
        $decoded = is_array(json_decode((string) $text, true)) ? json_decode((string) $text, true) : [];

        $capabilities = $context['approved_capabilities'] ?? [];

        $postText = $this->contextBuilder->sanitizeTransactionalClaims(
            trim((string) ($decoded['post_text'] ?? '')),
            $capabilities,
        );
        if (blank($postText)) {
            $this->logGeneration($post, $startedAt, false, 'openai_empty_response', $diagnostics);

            throw new RuntimeException('openai_empty_response');
        }

        [$ctaType, $ctaUrl] = $this->guardCta(
            $decoded['cta_type'] ?? null,
            $decoded['cta_url'] ?? null,
            $capabilities,
        );

        $result = [
            'post_text' => Str::limit($postText, 1500),
            'cta_type' => $ctaType,
            'cta_url' => $ctaUrl,
            'language_code' => filled($decoded['language_code'] ?? null) ? (string) $decoded['language_code'] : null,
        ];

        $this->logGeneration($post, $startedAt, true, null, $diagnostics);

        return $result;
    }

    /**
     * Sanitize STORED suggestion copy through the CURRENT grounding path so
     * old copy cannot bypass the transactional-claim rules added in Google
     * Posts. No provider call; deterministic and testable.
     */
    public function sanitizeHandoffCopy(LocationSeoSuggestion $post): string
    {
        if (blank($post->suggested_post_text)) {
            return '';
        }

        $context = $this->contextBuilder->build($post);
        $capabilities = $context['approved_capabilities'] ?? [];

        $sanitized = $this->contextBuilder->sanitizeTransactionalClaims(
            trim((string) $post->suggested_post_text),
            $capabilities,
        );

        return Str::limit($sanitized, 1500);
    }

    /**
     * Customer-safe failure copy. Provider codes/messages are logged internally
     * but are never shown to ordinary customers.
     */
    public static function customerFacingReason(Throwable $exception): string
    {
        return 'Could not generate the post. Please try again.';
    }

    /**
     * AI-recommended CTA must be grounded. BOOK/ORDER/SHOP/SIGN_UP require the
     * matching approved capability, CALL requires a confirmed phone, LEARN_MORE
     * requires a verified business URL, and a URL is never invented.
     *
     * @param  array<string, mixed>  $capabilities
     * @return array{0: string|null, 1: string|null}
     */
    private function guardCta(mixed $type, mixed $url, array $capabilities): array
    {
        $type = filled($type) ? strtoupper((string) $type) : null;
        $url = filled($url) ? (string) $url : null;

        if (! in_array($type, ['BOOK', 'ORDER', 'SHOP', 'LEARN_MORE', 'SIGN_UP', 'CALL'], true)) {
            return [null, null];
        }

        $requiresCapability = match ($type) {
            'BOOK' => 'booking',
            'ORDER' => 'ordering',
            'SHOP' => 'shop',
            'SIGN_UP' => 'signup',
            'CALL' => 'call',
            default => null,
        };

        if ($requiresCapability !== null && ! ($capabilities[$requiresCapability] ?? false)) {
            return [null, null];
        }

        $verifiedUrls = $capabilities['verified_urls'] ?? [];

        if (filled($url) && ! $this->isKnownUrl($url, $verifiedUrls)) {
            return [null, null];
        }

        if ($type === 'LEARN_MORE' && blank($url)) {
            return [null, null];
        }

        if ($type === 'CALL') {
            return [$type, null];
        }

        if ($type !== 'LEARN_MORE' && blank($url)) {
            return [null, null];
        }

        return [$type, $url];
    }

    /**
     * @param  array<string>  $verifiedUrls
     */
    private function isKnownUrl(string $url, array $verifiedUrls): bool
    {
        $normalized = rtrim($url, '/');

        foreach ($verifiedUrls as $verifiedUrl) {
            if (rtrim((string) $verifiedUrl, '/') === $normalized) {
                return true;
            }
        }

        return false;
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You write short, specific Google Business Profile posts for a multi-location
business. Return ONLY JSON matching the schema.

Rules:
- Ground every statement in the supplied context: customer idea, approved
  business facts, Greplio suggestion context, review evidence, verified event
  facts, official profile data, business type, and brand voice.
- Do NOT invent services, offers, prices, events, hours, medical claims,
  testimonials, guarantees, or urgency.
- Do NOT quote or paraphrase individual reviews as testimonials; review
  evidence may only be used as general, anonymized context.
- If a fact is uncertain, omit it or ask the reader to check.
- Do NOT use generic filler like "Looking for something to do nearby?" when
  real context exists. Write something specific to this business.
- Distinguish FACT from unsupported conversion language. Facts (e.g. "Sunday
  brunch every Sunday 10:00-15:00") may be stated directly. Do NOT use
  transactional action phrases such as "Reserve your table", "Book now",
  "Order today", "Buy tickets", or "Sign up" unless the approved_capabilities
  section explicitly lists that capability. A website existing is NOT evidence
  of online booking or ordering. Natural grounded calls like "Visit us this Sunday"
  are acceptable for a physical business location.
- Keep the post under ~1500 characters, natural, and customer-safe.
- Match the location language when supplied.
- Suggest a CTA only from: BOOK, ORDER, SHOP, LEARN_MORE, SIGN_UP, CALL.
  BOOK/ORDER/SHOP/SIGN_UP may only be suggested when approved_capabilities
  lists the matching capability; CALL only when a phone is confirmed; LEARN_MORE
  only with a real verified URL from the context. Never invent a CTA URL; use
  only the business website/source URL present in the context, otherwise return
  null for both cta_type and cta_url.
- Google posts are never auto-published; a human always reviews.
PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['post_text', 'cta_type', 'cta_url', 'language_code'],
            'properties' => [
                'post_text' => ['type' => 'string'],
                'cta_type' => ['type' => ['string', 'null']],
                'cta_url' => ['type' => ['string', 'null']],
                'language_code' => ['type' => ['string', 'null']],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postWithRetry(array $payload): Response
    {
        $attempts = (int) config('services.greplio.google_post_ai_max_attempts', 2);
        $lastResponse = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::baseUrl($this->baseUrl())
                    ->withToken($this->apiKey())
                    ->acceptJson()
                    ->asJson()
                    ->timeout((int) config('services.greplio.google_post_ai_timeout', 60))
                    ->connectTimeout((int) config('services.greplio.google_post_ai_connect_timeout', 5))
                    ->post('/responses', $payload);
            } catch (ConnectionException) {
                if ($attempt >= $attempts) {
                    throw new RuntimeException('openai_network_error');
                }

                continue;
            }

            if (! $response->serverError() || $attempt >= $attempts) {
                return $response;
            }

            $lastResponse = $response;
        }

        return $lastResponse ?? throw new RuntimeException('openai_unknown_error');
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function extractText(?array $json): string
    {
        if (! is_array($json)) {
            return '';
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
                    if (is_array($part) && ($part['type'] ?? null) === 'output_text') {
                        return (string) ($part['text'] ?? '');
                    }
                }
            }
        }

        return (string) ($json['text'] ?? '');
    }

    private function baseUrl(): string
    {
        return (string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1');
    }

    private function apiKey(): string
    {
        $key = (string) config('services.greplio.openai_api_key');
        if (blank($key)) {
            throw new RuntimeException('openai_api_key_not_configured');
        }

        return $key;
    }

    private function model(): string
    {
        return (string) config('services.greplio.google_post_text_model', 'gpt-4.1-mini');
    }

    private function maxOutputTokens(): int
    {
        return (int) config('services.greplio.google_post_ai_max_output_tokens', 1200);
    }

    /**
     * @return array<string, mixed>
     */
    private function diagnostics(Response $response): array
    {
        $json = $response->json();
        $json = is_array($json) ? $json : [];

        return [
            'http_status' => $response->status(),
            'provider_error_code' => data_get($json, 'error.code'),
            'provider_error_message' => Str::limit((string) data_get($json, 'error.message'), 300),
            'request_id' => $response->header('x-request-id') ?: null,
        ];
    }

    private function reasonForResponse(Response $response): string
    {
        return match (true) {
            $response->status() === 400 => 'openai_400_bad_request',
            $response->status() === 401 => 'openai_401_auth',
            $response->status() === 403 => 'openai_403_forbidden',
            $response->status() === 404 => 'openai_404_model_not_found',
            $response->status() === 429 => 'openai_429_rate_limit',
            $response->status() >= 500 => 'openai_5xx',
            default => 'openai_unknown_error',
        };
    }

    /**
     * @param  array<string, mixed>  $diagnostics
     */
    private function logGeneration(LocationSeoSuggestion $post, float $startedAt, bool $success, ?string $failureReason, array $diagnostics): void
    {
        $context = [
            'operation' => 'google_post_text',
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => $post->id,
            'model' => $this->model(),
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => $success,
            'failure_reason' => $failureReason,
            'http_status' => $diagnostics['http_status'] ?? null,
            'provider_error_code' => $diagnostics['provider_error_code'] ?? null,
            'request_id' => $diagnostics['request_id'] ?? null,
        ];

        if ($success) {
            Log::info('Google post AI text generated.', $context);

            return;
        }

        Log::warning('Google post AI text generation failed.', $context);
    }
}
