<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\MarketingMediaStatus;
use App\Models\MarketingMedia;
use App\Models\MarketingPost;
use App\Services\Greplio\Ai\GreplioAiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Marketing image generation.
 *
 * Reuses the existing Greplio OpenAI image configuration/provider (the same
 * account and endpoint as GooglePostImageGenerator) rather than introducing a
 * second image AI stack. Output is stored through Greplio's normal storage
 * before anything else touches it.
 */
class MarketingImageGenerator
{
    public function __construct(private readonly MarketingCostGuard $costGuard) {}

    /**
     * @return array{ok: bool, media: ?MarketingMedia, error: ?string}
     */
    public function generate(MarketingPost $post, ?string $concept = null, ?string $altText = null): array
    {
        if (! $this->costGuard->allowImage()) {
            return ['ok' => false, 'media' => null, 'error' => 'daily_image_limit_reached'];
        }

        $prompt = $this->buildPrompt($post, $concept, $altText);
        $startedAt = microtime(true);

        try {
            $response = $this->postWithRetry([
                'model' => $this->model(),
                'prompt' => $prompt,
                'n' => 1,
                'size' => (string) config('services.greplio.marketing.image.size', '1024x1024'),
                'quality' => (string) config('services.greplio.marketing.image.quality', 'medium'),
                'output_format' => (string) config('services.greplio.marketing.image.output_format', 'png'),
            ]);
        } catch (ConnectionException) {
            return $this->fail($post, 'network_error', $startedAt);
        } catch (RuntimeException $exception) {
            return $this->fail($post, $exception->getMessage(), $startedAt);
        }

        if ($response->failed()) {
            return $this->fail($post, 'provider_status_'.$response->status(), $startedAt);
        }

        $b64 = data_get($response->json(), 'data.0.b64_json');

        if (! is_string($b64) || $b64 === '') {
            return $this->fail($post, 'empty_response', $startedAt);
        }

        $bytes = base64_decode($b64, true);

        if ($bytes === false || $bytes === '') {
            return $this->fail($post, 'invalid_payload', $startedAt);
        }

        $disk = Storage::disk('public');
        $path = 'greplio/marketing/'.date('Y/m/d').'/'.Str::uuid().'.png';
        $disk->put($path, $bytes);

        $dimensions = @getimagesizefromstring($bytes) ?: null;

        $media = MarketingMedia::query()->create([
            'marketing_post_id' => $post->getKey(),
            'type' => 'image',
            'disk' => 'public',
            'storage_path' => $path,
            'mime' => 'image/png',
            'width' => is_array($dimensions) ? ($dimensions[0] ?? null) : null,
            'height' => is_array($dimensions) ? ($dimensions[1] ?? null) : null,
            'alt_text' => $altText ?: $post->internal_title,
            'generation_prompt' => $prompt,
            'provider' => (string) config('services.greplio.marketing.image.provider', 'openai'),
            'model' => $this->model(),
            'status' => MarketingMediaStatus::READY->value,
        ]);

        Log::info('greplio.marketing.image_generated', [
            'marketing_post_uuid' => $post->uuid,
            'model' => $this->model(),
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return ['ok' => true, 'media' => $media, 'error' => null];
    }

    public function buildPrompt(MarketingPost $post, ?string $concept = null, ?string $altText = null): string
    {
        $concept = trim((string) ($concept ?: ($post->prompt_snapshot['image_concept'] ?? $post->topic ?: $post->internal_title)));

        return implode(' ', [
            'Photographic, modern, clean marketing image for a business audience.',
            'Subject: '.Str::limit($concept, 300, '').'.',
            'Scene: multi-location business operations, customer experience, or reputation management context.',
            'Composition: image-first, generous negative space, natural light, professional photography.',
            'No embedded text, no readable words, no logos, no watermarks, no UI screenshots, no charts or fabricated numbers.',
            'Do not depict fake Google interfaces, fake reviews, or identifiable real people or brands.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postWithRetry(array $payload): Response
    {
        $attempts = max(1, (int) config('services.greplio.google_post_ai_max_attempts', 2));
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
            } catch (ConnectionException $exception) {
                if ($attempt >= $attempts) {
                    throw $exception;
                }

                continue;
            }

            if (! $response->serverError() || $attempt >= $attempts) {
                return $response;
            }

            $lastResponse = $response;
        }

        return $lastResponse ?? throw new RuntimeException('image_unknown_error');
    }

    /**
     * @return array{ok: bool, media: null, error: string}
     */
    private function fail(MarketingPost $post, string $reason, float $startedAt): array
    {
        Log::warning('greplio.marketing.image_failed', [
            'marketing_post_uuid' => $post->uuid,
            'reason' => $reason,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return ['ok' => false, 'media' => null, 'error' => $reason];
    }

    private function baseUrl(): string
    {
        return (string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1');
    }

    private function apiKey(): string
    {
        $key = (string) config('services.greplio.openai_api_key');

        if (blank($key)) {
            throw new RuntimeException('image_provider_not_configured');
        }

        return $key;
    }

    private function model(): string
    {
        return (string) (config('services.greplio.marketing.image.model')
            ?: config('services.greplio.google_post_image_model', 'gpt-image-2'));
    }

    public static function safeReason(Throwable|GreplioAiException $exception): string
    {
        return 'Could not generate the marketing image.';
    }
}
