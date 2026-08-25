<?php

namespace App\Services\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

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
    public function generate(LocationSeoSuggestion $post): array
    {
        $prompt = $this->promptFor($post);

        $response = Http::baseUrl($this->baseUrl())
            ->withToken($this->apiKey())
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.greplio.google_post_ai_timeout', 60))
            ->connectTimeout((int) config('services.greplio.google_post_ai_connect_timeout', 5))
            ->post('/images/generations', [
                'model' => $this->model(),
                'prompt' => $prompt,
                'n' => 1,
                'size' => (string) config('services.greplio.google_post_image_size', '1024x1024'),
                'quality' => (string) config('services.greplio.google_post_image_quality', 'medium'),
                'response_format' => 'b64_json',
            ]);

        if ($response->failed()) {
            throw new RuntimeException('openai_image_'.$response->status());
        }

        $json = $response->json();
        $b64 = data_get($json, 'data.0.b64_json');

        if (! is_string($b64) || blank($b64)) {
            throw new RuntimeException('openai_image_empty_response');
        }

        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) === 0) {
            throw new RuntimeException('openai_image_invalid_payload');
        }

        $disk = Storage::disk('public');
        $path = 'google-posts/'.date('Y/m/d').'/'.Str::uuid().'.png';
        $disk->put($path, $bytes);

        return [
            'path' => $path,
            'url' => $disk->url($path),
            'prompt' => $prompt,
        ];
    }

    private function promptFor(LocationSeoSuggestion $post): string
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

        if ($idea?->content) {
            $prompt .= '. The post is about: '.Str::limit($idea->content, 300);
        } elseif ($post->suggested_post_text) {
            $prompt .= '. The post is about: '.Str::limit($post->suggested_post_text, 300);
        } else {
            $prompt .= '. General welcoming local-business atmosphere.';
        }

        $prompt .= '. Style: professional, natural, warm, no text or logos baked into the image, no fake review quotes, no invented products, no identifiable people as patients or customers, no before/after medical imagery, no misleading claims.';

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
}
