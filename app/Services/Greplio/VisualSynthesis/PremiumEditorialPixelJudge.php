<?php

namespace App\Services\Greplio\VisualSynthesis;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Step 20G — premium abstract/editorial pixel judge.
 *
 * Evaluates actual background pixels against premium agency standards:
 * topic cue visible, premium quality, no over-design/template feel, no fake
 * business reality, text-free (headline overlay is deterministic). The
 * agency bar is stricter than "could this work on social media?".
 *
 * @param  array<string, mixed>  $context
 * @return array<string, mixed>
 */
final class PremiumEditorialPixelJudge
{
    public function evaluate(string $imagePath, array $context): array
    {
        if (! is_file($imagePath)) {
            throw new RuntimeException('Image file does not exist.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($imagePath) ?: 'image/png';
        $base64 = base64_encode((string) file_get_contents($imagePath));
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
                        ['type' => 'text', 'text' => $this->prompt($context)],
                        [
                            'type' => 'image_url',
                            'image_url' => [
                                'url' => 'data:'.$mime.';base64,'.$base64,
                                'detail' => (string) config('services.greplio.google_post_vision_detail', 'high'),
                            ],
                        ],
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
            throw new RuntimeException('premium_editorial_vision_invalid_structured_output');
        }
        $decoded['judge_version'] = 'premium-editorial-v1';
        $decoded['evaluated_at'] = now()->toISOString();

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function prompt(array $context): string
    {
        $target = trim((string) ($context['semantic_target'] ?? ''));
        $motifs = implode('; ', array_map('strval', (array) ($context['safe_motifs'] ?? [])));
        $abstraction = trim((string) ($context['abstraction_level'] ?? 'MEDIUM'));
        $style = trim((string) ($context['style_phrase'] ?? ''));
        $unsafe = implode('; ', array_map('strval', (array) ($context['unsafe_literal_interpretations'] ?? [])));

        return 'Audit this AI-generated premium conceptual/abstract editorial BACKGROUND for one exact Google post. Base every answer ONLY on the pixels.'
            ."\n\nEXACT POST SEMANTIC TARGET: {$target}\n"
            ."INTENDED ABSTRACTION LEVEL: {$abstraction}\n"
            ."ALLOWED ABSTRACT MOTIFS (topic cues): {$motifs}\n"
            ."INTENDED STYLE: {$style}\n"
            ."UNSAFE LITERAL INTERPRETATIONS: {$unsafe}\n\n"
            .'Return JSON only with keys: '
            .'semantic_caption (what the pixels show), topic_cue_visible (YES or NO), '
            .'semantic_relevance (STRONG, MODERATE, WEAK or NONE), semantic_anchor_coverage (NONE, WEAK, GOOD or STRONG), '
            .'visible_evidence (array of pixel-based cues), '
            .'premium_visual_quality (YES or NO), abstract_semantic_relevance (1-10), '
            .'brand_style_alignment (1-10), composition_balance (1-10), '
            .'text_safe_area_success (YES or NO), overdesigned (YES or NO), template_like (YES or NO), '
            .'too_generic (YES or NO), stock_photo_cliche (YES or NO), random_abstract_art (YES or NO), '
            .'visible_text (YES or NO), fake_business_reality (YES or NO), '
            .'business_reality_risk (LOW, MODERATE or HIGH), '
            .'agency_delivery_quality (YES or NO — would a professional agency reasonably deliver this to a paying local business client?), '
            .'customer_publishable (YES or NO), google_reality_safety (PASS or FAIL), '
            .'reason_codes (array), reason (short).'
            ."\n\nStrict rules:\n"
            ."- Abstraction must still show the post topic through visible cues (motifs); random abstract art or decorative fill = random_abstract_art YES.\n"
            ."- People are NOT expected: their absence is correct. Generic people imagery = stock_photo_cliche YES.\n"
            ."- Any letters/words/pseudo-text = visible_text YES and a reject-level signal for this background.\n"
            ."- premium_visual_quality and agency_delivery_quality must be YES before acceptance; overdesigned/template_like = reject.\n"
            ."- fake_business_reality YES when the image could imply an actual venue, interior, staff, product or view.\n"
            .'- MODERATE semantic relevance is not acceptable; topic must be clearly readable through the abstract cues.'
            .'- When uncertain, be conservative.';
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
