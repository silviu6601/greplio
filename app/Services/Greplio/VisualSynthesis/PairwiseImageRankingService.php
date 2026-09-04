<?php

namespace App\Services\Greplio\VisualSynthesis;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Step 20E — pairwise image ranking for one exact post.
 *
 * Used when multiple candidates exist for the same post: which image better
 * represents THIS post? Criteria: semantic hook, visual quality, truth
 * safety, distinctiveness, publishability. Reasons are persisted.
 */
final class PairwiseImageRankingService
{
    /**
     * @param  array<string, mixed>  $postContext  post semantic target + hook
     * @return array<string, mixed>
     */
    public function compare(string $imageAPath, string $imageBPath, array $postContext): array
    {
        $response = Http::baseUrl($this->baseUrl())
            ->withToken($this->apiKey())
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.greplio.google_post_vision_timeout', 180))
            ->connectTimeout((int) config('services.greplio.google_post_vision_connect_timeout', 10))
            ->post('/chat/completions', [
                'model' => (string) config('services.greplio.google_post_vision_model', 'gpt-4.1'),
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $this->prompt($postContext)],
                        $this->imagePart($imageAPath, 'IMAGE_A'),
                        $this->imagePart($imageBPath, 'IMAGE_B'),
                    ],
                ]],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('openai_vision_'.$response->status());
        }

        $content = trim((string) ($response->json('choices.0.message.content') ?? ''));
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
        $content = preg_replace('/\s*```$/i', '', $content);
        $decoded = json_decode((string) $content, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('pairwise_ranking_invalid_structured_output');
        }

        $decoded['evaluated_at'] = now()->toISOString();

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $postContext
     */
    private function prompt(array $postContext): string
    {
        $target = trim((string) ($postContext['semantic_target'] ?? ''));
        $hook = trim((string) ($postContext['visual_hook'] ?? ''));

        return 'Two candidate marketing images (IMAGE_A and IMAGE_B) are shown for ONE exact post.'
            ."\n\nPOST SEMANTIC TARGET: {$target}\n"
            ."REQUIRED VISUAL SEMANTIC HOOK: {$hook}\n\n"
            .'Return JSON only with keys: winner (IMAGE_A, IMAGE_B or TIE), semantic_hook (which image shows the hook better, with pixel evidence), '
            .'visual_quality, truth_safety, distinctiveness, publishability (each: IMAGE_A, IMAGE_B or TIE), reason (short). '
            .'Base every answer on pixels. Beauty must not beat a visible post-specific hook.';
    }

    /**
     * @return array<string, mixed>
     */
    private function imagePart(string $path, string $label): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('pairwise_image_missing:'.$label);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/png';

        return [
            'type' => 'image_url',
            'image_url' => [
                'url' => 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path)),
                'detail' => 'high',
            ],
        ];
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
}
