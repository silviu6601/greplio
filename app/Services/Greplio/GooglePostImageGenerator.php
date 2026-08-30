<?php

namespace App\Services\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Durable AI image generation for Google Business Profile posts.
 *
 * Uses the existing OpenAI account/configuration. The generated image is
 * downloaded from the provider response (b64) and stored as durable
 * application media on the public disk before it is ever shown to a customer.
 */
class GooglePostImageGenerator
{
    /**
     * @return array{path: string, url: string, prompt: string}
     */
    public function generate(LocationSeoSuggestion $post, ?string $visualDirection = null): array
    {
        $startedAt = microtime(true);
        $prompt = $this->promptFor($post, $visualDirection);

        $response = $this->postWithRetry([
            'model' => $this->model(),
            'prompt' => $prompt,
            'n' => 1,
            'size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'quality' => (string) config('services.greplio.google_post_image_quality', 'medium'),
            'output_format' => (string) config('services.greplio.google_post_image_output_format', 'png'),
        ]);
        $diagnostics = $this->diagnostics($response);

        if ($response->failed()) {
            $this->logGeneration($post, $startedAt, false, $this->reasonForResponse($response), $diagnostics);

            throw new RuntimeException('openai_image_'.$response->status());
        }

        $json = $response->json();
        $b64 = data_get($json, 'data.0.b64_json');

        if (! is_string($b64) || blank($b64)) {
            $this->logGeneration($post, $startedAt, false, 'openai_image_empty_response', $diagnostics);

            throw new RuntimeException('openai_image_empty_response');
        }

        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) === 0) {
            $this->logGeneration($post, $startedAt, false, 'openai_image_invalid_payload', $diagnostics);

            throw new RuntimeException('openai_image_invalid_payload');
        }

        $disk = Storage::disk('public');
        $path = 'google-posts/'.date('Y/m/d').'/'.Str::uuid().'.png';
        $disk->put($path, $bytes);

        $result = [
            'path' => $path,
            'url' => $disk->url($path),
            'prompt' => $prompt,
        ];

        $this->logGeneration($post, $startedAt, true, null, $diagnostics);

        return $result;
    }

    /**
     * Customer-safe failure copy. Provider codes/messages are logged internally
     * but are never shown to ordinary customers.
     */
    public static function customerFacingReason(Throwable $exception): string
    {
        return 'Could not generate the image. Please try again.';
    }

    private function promptFor(LocationSeoSuggestion $post, ?string $visualDirection = null): string
    {
        /** @var Location|null $location */
        $location = $post->location;

        $idea = $post->post_source === 'idea_source' && $post->post_source_record_id
            ? LocationContentIdea::query()->find($post->post_source_record_id)
            : null;

        $subject = $location?->name ?: 'the local business';
        $city = $location?->city;
        $snapshot = $location
            ? BusinessProfileSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first()
            : null;
        $businessType = $snapshot?->primary_category
            ?: ($snapshot?->additional_categories[0] ?? null);

        $prompt = "Professional, natural, commercially usable marketing visual for a Google Business Profile post for {$subject}";
        if (filled($businessType)) {
            $prompt .= " ({$businessType})";
        }
        if (filled($city)) {
            $prompt .= " in {$city}";
        }

        if (filled($visualDirection)) {
            $prompt .= '. Visual direction: '.$visualDirection;
        }

        if ($idea?->content) {
            $prompt .= '. The post is about: '.Str::limit($idea->content, 300);
        } elseif ($post->suggested_post_text) {
            $prompt .= '. The post is about: '.Str::limit($post->suggested_post_text, 300);
        } else {
            $prompt .= '. General welcoming local-business atmosphere.';
        }

        $prompt .= '. Style: professional, natural, warm, no text or logos baked into the image, no fake review quotes, no invented products, no identifiable people as patients or customers, no before/after medical imagery, no misleading claims.';

        if (filled($visualDirection)) {
            $prompt .= ' Editorial/conceptual marketing artwork only — do NOT reproduce an exact storefront, exact interior, exact terrace, exact skyline geometry, or real staff/customers; no signage, prices, hours, names, quotes, or readable text.';
        }

        return $prompt;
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
        return (string) config('services.greplio.google_post_image_model', 'gpt-image-1');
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
                    ->post('/images/generations', $payload);
            } catch (ConnectionException) {
                if ($attempt >= $attempts) {
                    throw new RuntimeException('openai_image_network_error');
                }

                continue;
            }

            if (! $response->serverError() || $attempt >= $attempts) {
                return $response;
            }

            $lastResponse = $response;
        }

        return $lastResponse ?? throw new RuntimeException('openai_image_unknown_error');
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
            $response->status() === 400 => 'openai_image_400_bad_request',
            $response->status() === 401 => 'openai_image_401_auth',
            $response->status() === 403 => 'openai_image_403_forbidden',
            $response->status() === 404 => 'openai_image_404_model_not_found',
            $response->status() === 429 => 'openai_image_429_rate_limit',
            $response->status() >= 500 => 'openai_image_5xx',
            default => 'openai_image_unknown_error',
        };
    }

    /**
     * @param  array<string, mixed>  $diagnostics
     */
    private function logGeneration(LocationSeoSuggestion $post, float $startedAt, bool $success, ?string $failureReason, array $diagnostics): void
    {
        $context = [
            'operation' => 'google_post_image',
            'tenant_id' => $post->tenant_id,
            'location_id' => $post->location_id,
            'post_id' => $post->id,
            'model' => $this->model(),
            'size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => $success,
            'failure_reason' => $failureReason,
            'http_status' => $diagnostics['http_status'] ?? null,
            'provider_error_code' => $diagnostics['provider_error_code'] ?? null,
            'request_id' => $diagnostics['request_id'] ?? null,
        ];

        if ($success) {
            Log::info('Google post AI image generated.', $context);

            return;
        }

        Log::warning('Google post AI image generation failed.', $context);
    }
}
