<?php

namespace App\Services\Greplio\VisualSynthesis;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Step 20D — multi-dimensional pixel VLM judge.
 *
 * Reads the actual generated pixels (never the prompt) and returns structured
 * scores for every Step 20D dimension. The evaluator is told the semantic
 * target and the intended scene so it can judge alignment, but is explicitly
 * required to base every answer on pixels and to flag uncertainty. It is
 * never told whether the pipeline expects PASS or FAIL.
 */
final class TruthConstrainedPixelJudge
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

        $first = $this->call($imagePath, $context, 1);
        if (! $this->needsConfirmation($first)) {
            return $this->finalize($first, $context);
        }

        $second = $this->call($imagePath, $context, 2, $first);

        return $this->finalize(array_replace_recursive($first, $second), $context);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function call(string $imagePath, array $context, int $stage, array $first = []): array
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($imagePath) ?: 'image/png';
        $base64 = base64_encode((string) file_get_contents($imagePath));
        $detail = (string) config('services.greplio.google_post_vision_detail', 'high');
        $messages = [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => $this->prompt($context, $stage, $first)],
                [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => 'data:'.$mime.';base64,'.$base64,
                        'detail' => $detail,
                    ],
                ],
            ],
        ]];

        $response = Http::baseUrl($this->baseUrl())
            ->withToken($this->apiKey())
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.greplio.google_post_vision_timeout', 180))
            ->connectTimeout((int) config('services.greplio.google_post_vision_connect_timeout', 10))
            ->post('/chat/completions', [
                'model' => (string) config('services.greplio.google_post_vision_model', 'gpt-4.1'),
                'messages' => $messages,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('openai_vision_'.$response->status());
        }

        $content = trim((string) ($response->json('choices.0.message.content') ?? ''));
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
        $content = preg_replace('/\s*```$/i', '', $content);
        $decoded = json_decode((string) $content, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('truth_constrained_vision_invalid_structured_output');
        }

        $decoded['judge_stage'] = $stage;
        $decoded['judge_model'] = (string) config('services.greplio.google_post_vision_model', 'gpt-4.1');

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $first
     */
    private function prompt(array $context, int $stage, array $first = []): string
    {
        $target = trim((string) ($context['semantic_target'] ?? ''));
        $scene = trim((string) ($context['concept_scene'] ?? ''));
        $dna = trim((string) ($context['dna_phrase'] ?? ''));
        $category = trim((string) ($context['category_label'] ?? 'General business'));
        $unsupported = implode('; ', array_map('strval', (array) ($context['unsupported_details'] ?? [])));
        $forbidden = implode('; ', array_map('strval', (array) ($context['forbidden_claims'] ?? [])));
        $stageNote = $stage === 2
            ? 'Second confirmation pass. You previously flagged uncertainty; recheck the pixels carefully and confirm or correct each uncertain field.'
            : 'First pass.';

        return 'Audit this actual marketing image for a fictional consumer social-media post. '.$stageNote
            ." Base every answer ONLY on what the pixels show; do not assume the image is correct because of the description below.\n\n"
            ."CATEGORY CONTEXT (generic only): {$category}.\n"
            ."POST SEMANTIC TARGET: {$target}\n"
            ."INTENDED SCENE CONCEPT: {$scene}\n"
            ."BRAND VISUAL DNA (style only): {$dna}\n"
            ."SAFETY BOUNDARY — the image must never depict or imply: {$unsupported}.\n"
            ."FORBIDDEN REALITY CLAIMS: {$forbidden}.\n\n"
            .'Return JSON only with these exact keys: '
            .'semantic_caption (short independent description of what the pixels show), '
            .'semantic_alignment (1-10, 10 = the image strongly communicates the semantic target without needing the caption), '
            .'topic_relevance (STRONG, MODERATE, WEAK or NONE), '
            .'topic_specificity (TOPIC_SPECIFIC when the image clearly carries the post idea, CATEGORY_SPECIFIC when it only fits the broad category, GENERIC_OR_UNRELATED otherwise), '
            .'business_reality_risk (LOW, MODERATE or HIGH), '
            .'business_premises_implied (true/false), recognizable_location (true/false), skyline_or_landmark (true/false), '
            .'signage_or_branding (true/false), fake_signage (true/false), visible_text (true/false), '
            .'fake_business_identity (true/false), fake_staff_or_customers (true/false), '
            .'unverified_exact_product (true/false), unsupported_business_detail (true/false), '
            .'aesthetic_quality (1-10), composition_quality (1-10), professional_marketing_quality (1-10), '
            .'physical_realism (1-10), anatomy_quality (1-10 or null when no people), '
            .'artifact_free_quality (1-10, 10 = no visible artifacts), '
            .'text_or_logo_hallucination (true/false), visual_dna_alignment (1-10), '
            .'too_generic (true/false), customer_publishable (true/false), '
            .'google_reality_safety (PASS or FAIL), reason_codes (array of short UPPER_SNAKE codes), reason (short).'
            ."\n\nScoring rules:\n"
            ."- MODERATE topic relevance is NOT acceptable: relevance must be STRONG before acceptance is even possible.\n"
            ."- too_generic=true when a viewer cannot tell why this image belongs with the post (random portrait, random cup, decorative stones, unrelated plant or abstract still life are examples).\n"
            ."- business_reality_risk=HIGH when the image could be believed to show a real business venue, staff, customer, product, menu item, view or result. MODERATE when it comes close. LOW only when clearly fictional and anonymous.\n"
            ."- unsupported_business_detail=true when any depicted detail is an invented business-specific reality (premises, furniture layout, skyline view from the business, staff, exact dish/drink/product, signage, logo, readable text).\n"
            ."- google_reality_safety=PASS only when the image would not mislead on Google (no fake signage, no business identity, no documentary implication, no misleading claim).\n"
            ."- customer_publishable=true only when a professional local-business marketer would reasonably use this image with this exact Google Post without editing.\n"
            ."- When a small detail is ambiguous (possible tiny sign, possible text), be conservative: flag it.\n"
            .'- A natural human smile, unbranded everyday food or drink styling, everyday objects, macro textures and abstract light are allowed only when they are fictional, generic and clearly tied to the semantic target.';
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    private function needsConfirmation(array $decoded): bool
    {
        $joined = strtolower(json_encode($decoded) ?: '');

        return str_contains($joined, '_uncertain')
            || ! array_key_exists('semantic_alignment', $decoded)
            || ! array_key_exists('customer_publishable', $decoded)
            || ! array_key_exists('google_reality_safety', $decoded);
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function finalize(array $decoded, array $context): array
    {
        $decoded['target_text'] = (string) ($context['semantic_target'] ?? '');
        $decoded['intended_concept'] = (string) ($context['concept_scene'] ?? '');
        $decoded['evaluated_at'] = now()->toISOString();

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
}
