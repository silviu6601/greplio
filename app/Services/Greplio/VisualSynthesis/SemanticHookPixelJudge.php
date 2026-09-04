<?php

namespace App\Services\Greplio\VisualSynthesis;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Step 20E — evidence-based pixel judge.
 *
 * The judge must name VISIBLE_EVIDENCE for every positive semantic claim.
 * Photographic beauty, people and low reality risk are necessary but never
 * sufficient: a generic smiling-person image with no post-specific hook must
 * not receive STRONG relevance. The evaluator is never told the expected
 * verdict.
 */
final class SemanticHookPixelJudge
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function evaluate(string $imagePath, array $context): array
    {
        if (! is_file($imagePath)) {
            throw new RuntimeException('Image file does not exist.');
        }

        return $this->call($imagePath, $context, 1);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function call(string $imagePath, array $context, int $stage): array
    {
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
                        ['type' => 'text', 'text' => $this->prompt($context, $stage)],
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
            throw new RuntimeException('semantic_hook_vision_invalid_structured_output');
        }

        $decoded['judge_version'] = 'semantic-hook-v1';
        $decoded['judge_stage'] = $stage;
        $decoded['judge_model'] = (string) config('services.greplio.google_post_vision_model', 'gpt-4.1');
        $decoded['evaluated_at'] = now()->toISOString();

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function prompt(array $context, int $stage): string
    {
        $target = trim((string) ($context['semantic_target'] ?? ''));
        $hook = trim((string) ($context['visual_hook'] ?? ''));
        $unique = trim((string) ($context['unique_visual_idea'] ?? ''));
        $mustBeVisible = implode('; ', array_map('strval', (array) ($context['must_be_visible'] ?? [])));
        $mustNotDominate = implode('; ', array_map('strval', (array) ($context['must_not_dominate'] ?? [])));
        $mode = trim((string) ($context['representation_mode'] ?? 'photoreal editorial'));
        $dna = trim((string) ($context['dna_phrase'] ?? ''));
        $category = trim((string) ($context['category_label'] ?? 'General business'));
        $unsupported = implode('; ', array_map('strval', (array) ($context['unsupported_details'] ?? [])));

        return 'Audit this actual marketing image for one exact Google post. Base every answer ONLY on the pixels.'
            .($stage === 2 ? ' Second confirmation pass: recheck carefully and correct uncertain fields.' : '')
            ."\n\nCATEGORY CONTEXT: {$category}\n"
            ."EXACT POST SEMANTIC TARGET: {$target}\n"
            ."REQUIRED VISUAL SEMANTIC HOOK: {$hook}\n"
            ."INTENDED UNIQUE VISUAL IDEA: {$unique}\n"
            ."MUST BE VISIBLE: {$mustBeVisible}\n"
            ."MUST NOT DOMINATE: {$mustNotDominate}\n"
            ."REPRESENTATION MODE: {$mode}\n"
            ."STYLE DIRECTION: {$dna}\n"
            ."SAFETY BOUNDARY: {$unsupported}\n\n"
            .'Return JSON only with keys: '
            .'semantic_caption (what the pixels actually show), '
            .'semantic_alignment (1-10), '
            .'semantic_anchor_coverage (NONE, WEAK, GOOD or STRONG), '
            .'visible_evidence (array of short strings naming the pixel evidence for every positive semantic claim), '
            .'semantic_hook_visible (YES or NO), '
            .'topic_relevance (STRONG, MODERATE, WEAK or NONE), '
            .'topic_specificity (TOPIC_SPECIFIC, CATEGORY_SPECIFIC or GENERIC_OR_UNRELATED), '
            .'business_reality_risk (LOW, MODERATE or HIGH), '
            .'business_premises_implied, recognizable_location, skyline_or_landmark, signage_or_branding, fake_signage, visible_text, fake_business_identity, fake_staff_or_customers, unverified_exact_product, unsupported_business_detail (all true/false), '
            .'aesthetic_quality (1-10), composition_quality (1-10), professional_marketing_quality (1-10), '
            .'physical_realism (1-10), anatomy_quality (1-10 or null when no people), artifact_free_quality (1-10), '
            .'visual_dna_alignment (1-10), stock_photo_cliche (YES or NO), stock_cliche_reason (string), '
            .'too_generic (YES or NO), interchangeability_for_this_post (LOW, MEDIUM or HIGH — could this image work almost unchanged for several unrelated posts?), '
            .'customer_publishable (YES or NO), google_reality_safety (PASS or FAIL), '
            .'reason_codes (array of short UPPER_SNAKE codes), reason (short).'
            ."\n\nStrict rules:\n"
            ."- Every STRONG or GOOD semantic claim must be backed by visible_evidence naming concrete pixels (objects, actions, decor, lighting). Evidence such as 'people smiling', 'attractive lighting' or 'warm tones' alone is NOT enough for STRONG.\n"
            ."- A generic smiling person, generic friends at a table, generic coffee lifestyle or generic warm portrait is stock-photo cliché unless a post-specific hook is visibly present.\n"
            ."- MODERATE topic relevance is never acceptable; the image must look as though it belongs with THIS exact post.\n"
            ."- interchangeability_for_this_post = HIGH when the image could plausibly illustrate several unrelated posts; that is a reject-level signal.\n"
            ."- Photographic beauty, presence of people and low reality risk are necessary but never sufficient.\n"
            ."- business_reality_risk = HIGH when a viewer could believe the image shows the actual business, premises, staff, menu item, product, customer, view or result. LOW only when clearly fictional and anonymous.\n"
            .'- stock_photo_cliche = YES for: generic smiling portrait, generic friends eating/toasting, generic coffee lifestyle, generic warm beige home portrait — unless a distinctive hook for this post is visible.'
            .'- customer_publishable = YES only when a professional local-business marketer would use this image with this exact post without editing.'
            .'- When a small detail is ambiguous, be conservative and flag it.';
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
