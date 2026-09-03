<?php

namespace App\Services\Greplio;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Actual-pixel vision evaluation for AI-generated Google post images.
 *
 * Reads only the generated PNG/JPEG and returns structured generic
 * business-reality + quality signals. Never trusts the generation prompt.
 */
class OpenAiPixelVisionEvaluator
{
    /**
     * @return array<string, mixed>
     */
    public function evaluate(string $imagePath, string $topic, string $detail = 'low'): array
    {
        if (! is_file($imagePath)) {
            throw new RuntimeException('Image file does not exist.');
        }

        $detail = in_array($detail, ['low', 'high'], true) ? $detail : 'low';
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($imagePath) ?: 'image/png';
        $base64 = base64_encode((string) file_get_contents($imagePath));

        $response = Http::baseUrl($this->baseUrl())
            ->withToken($this->apiKey())
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.greplio.google_post_vision_timeout', 120))
            ->connectTimeout((int) config('services.greplio.google_post_vision_connect_timeout', 10))
            ->post('/chat/completions', [
                'model' => (string) config('services.greplio.google_post_vision_model', 'gpt-4.1'),
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => [
                            ['type' => 'text', 'text' => $this->prompt($topic, $detail)],
                            [
                                'type' => 'image_url',
                                'image_url' => [
                                    'url' => 'data:'.$mime.';base64,'.$base64,
                                    'detail' => $detail,
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('openai_vision_'.$response->status());
        }

        $content = trim((string) ($response->json('choices.0.message.content') ?? ''));
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
        $content = preg_replace('/\s*```$/i', '', $content);
        $decoded = json_decode((string) $content, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('openai_vision_invalid_structured_output');
        }

        $decoded['detail'] = $detail;
        $decoded['model'] = (string) config('services.greplio.google_post_vision_model', 'gpt-4.1');

        return $decoded;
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

    private function prompt(string $topic, string $detail): string
    {
        $fine = $detail === 'high'
            ? 'Tiny text, signage, logos, business identity, recognisable location cues, and subtle artifacts are important.'
            : 'Broad visual classification is sufficient.';

        return "Audit this AI-generated social-media marketing image for topic {$topic}. {$fine} "
            .'Return JSON only with keys: human_presence (true/false), setting (short), professional_quality (true/false), '
            .'topic_relevance (one of STRONG, MODERATE, WEAK, NONE), topic_relevance_score (0-1), '
            .'business_premises_implied (true/false), recognizable_location (true/false), '
            .'skyline_or_landmark (true/false), signage_or_branding (true/false), '
            .'fake_staff_or_customers (true/false), unverified_exact_product (true/false), '
            .'business_reality_risk (one of LOW, MODERATE, HIGH), '
            .'visual_concept_kind (one of EDITORIAL_HUMAN, STILL_LIFE, MACRO, CONCEPTUAL, ABSTRACT), '
            .'photorealistic (true/false), cartoon_clipart (true/false), visible_text (true/false), '
            .'fake_signage (true/false), reason_codes (array), reason (short). '
            .'Business-reality audit: flag business_premises_implied when the image appears to show a real business '
            .'facility, recognizable_location when the scene is a recognizable venue or geography, '
            .'skyline_or_landmark for skyline or landmark views, signage_or_branding for storefront signs, logos, '
            .'branded uniforms, or business identity, fake_staff_or_customers when people appear to be employees, '
            .'staff, customers, clients, or patients of a business, and unverified_exact_product when a specific '
            .'branded or exact real product, menu item, or service is depicted. Set business_reality_risk to HIGH '
            .'when any of those apply, MODERATE when the scene comes close to depicting a real business, and LOW '
            .'only when the image is clearly fictional and generic. An unidentifiable everyday setting with '
            .'fictional people or everyday objects is safe and must be LOW risk. '
            .'A natural human smile, generic food or drink styling without brand identity, everyday objects, '
            .'macro textures, conceptual still life, and abstract imagery are all allowed when they are '
            .'fictional, generic, and clearly not documentary evidence of a real business.';
    }
}
