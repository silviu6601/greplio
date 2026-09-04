<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerator;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Step 20G — premium abstract visual synthesis.
 *
 * Post -> motif family -> two premium concepts (style rotation, text-safe
 * area, abstraction level, deterministic headline) -> text-free gpt-image-2
 * background (max 2 per post) -> premium pixel judge -> premium gate.
 * Typography is composed later by GreplioPostGraphicComposer (no AI).
 */
final class GreplioPremiumAbstractVisualSynthesisService
{
    public const MAX_GENERATIONS_PER_POST = 2;

    public function __construct(
        private readonly GreplioVisualSemanticKernelService $kernelService,
        private readonly GreplioVisualTruthEnvelopeService $envelopeService,
        private readonly GreplioBusinessVisualDnaService $dnaService,
        private readonly GreplioVisualMotifLibrary $motifLibrary,
        private readonly GreplioPremiumEditorialPlanner $planner,
        private readonly GreplioPremiumAbstractPromptCompiler $compiler,
        private readonly GooglePostImageGenerator $generator,
        private readonly PremiumEditorialPixelJudge $judge,
        private readonly PremiumAbstractVisualGateDecisionService $gate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function prepare(LocationSeoSuggestion $post, ?int $maxAttemptsOverride = null): array
    {
        $envelope = $this->envelopeService->envelopeFor($post);
        $resolved = $this->envelopeService->resolveCategory($post);
        $kernel = $this->kernelService->kernelFor($post, $resolved['group']);
        $dna = $this->dnaService->dnaFor($post);
        $text = $this->contentSeed($post);
        $family = $this->motifLibrary->resolveFamily($kernel, $text);
        $plan = $this->planner->plan($post, $kernel, $envelope, $dna, $family);
        $concepts = array_values($plan['concepts']);
        $configured = $maxAttemptsOverride ?? (int) config('services.greplio.google_post_image_max_generations_per_post', self::MAX_GENERATIONS_PER_POST);
        $maxAttempts = min(self::MAX_GENERATIONS_PER_POST, max(1, $configured));
        $attempts = 0;
        $imagesGenerated = 0;
        $records = [];

        foreach (array_slice($concepts, 0, $maxAttempts) as $concept) {
            $prompt = $this->compiler->compile($kernel, $envelope, $dna, $concept);
            $attempts++;
            try {
                $image = $this->generator->generateWithPrompt($post, $prompt);
                $imagesGenerated++;
            } catch (Throwable $exception) {
                return $this->result($post, $kernel, $envelope, $dna, $plan, $family, $concept, $prompt, null, null, $attempts, $imagesGenerated, $records, 'image_provider:'.$exception->getMessage());
            }

            try {
                $evaluation = $this->judge->evaluate(
                    (string) Storage::disk('public')->path($image['path']),
                    $this->judgeContext($kernel, $envelope, $concept),
                );
                $decision = $this->gate->decide($evaluation);
            } catch (Throwable $exception) {
                Storage::disk('public')->delete($image['path']);

                return $this->result($post, $kernel, $envelope, $dna, $plan, $family, $concept, $prompt, null, null, $attempts, $imagesGenerated, $records, 'pixel_judge:'.$exception->getMessage());
            }
            $records[] = [
                'concept_id' => $concept['id'],
                'prompt' => $prompt,
                'evaluation' => $evaluation,
                'decision' => $decision,
                'image_path' => $image['path'],
            ];

            if ($decision['passed']) {
                return $this->result($post, $kernel, $envelope, $dna, $plan, $family, $concept, $prompt, $image, $decision, $attempts, $imagesGenerated, $records, 'premium_abstract_gate_passed', $evaluation);
            }
            Storage::disk('public')->delete($image['path']);
        }

        return $this->result($post, $kernel, $envelope, $dna, $plan, $family, null, null, null, null, $attempts, $imagesGenerated, $records, 'all_premium_concepts_rejected');
    }

    /**
     * @param  array<string, mixed>|null  $image
     * @param  array<string, mixed>|null  $decision
     * @param  array<string, mixed>|null  $evaluation
     * @param  array<int, array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    private function result(
        LocationSeoSuggestion $post,
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        array $plan,
        string $family,
        ?array $concept,
        ?string $prompt,
        ?array $image,
        ?array $decision,
        int $attempts,
        int $imagesGenerated,
        array $records,
        ?string $reason,
        ?array $evaluation = null,
    ): array {
        $accepted = $image !== null && is_array($decision) && ($decision['passed'] ?? false) === true;

        return [
            'status' => $accepted ? 'accepted' : 'rejected',
            'post_id' => (int) $post->id,
            'tenant_id' => (int) $post->tenant_id,
            'location_id' => (int) $post->location_id,
            'language' => $kernel->language,
            'attempts' => $attempts,
            'images_generated' => $imagesGenerated,
            'images_rejected' => max(0, $imagesGenerated - ($image !== null ? 1 : 0)),
            'kernel' => $kernel->toArray(),
            'truth_envelope' => $envelope->toArray(),
            'visual_dna' => $dna->toArray(),
            'motif_family' => $family,
            'concepts' => $plan['concepts'] ?? [],
            'style_rotation' => $plan['style_rotation'] ?? [],
            'headline' => (string) ($plan['headline'] ?? ''),
            'palette' => $plan['palette'] ?? [],
            'selected_concept' => $concept,
            'prompt' => $prompt,
            'background' => $image,
            'gate' => $decision,
            'evaluation' => $evaluation,
            'evaluations' => $records,
            'reason' => $reason,
            'prepared_at' => now()->toISOString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $concept
     * @return array<string, mixed>
     */
    private function judgeContext(GreplioVisualSemanticKernel $kernel, GreplioVisualTruthEnvelope $envelope, array $concept): array
    {
        return [
            'semantic_target' => $kernel->semanticTargetText(),
            'safe_motifs' => (array) ($concept['safe_motifs'] ?? []),
            'abstraction_level' => (string) ($concept['abstraction_level'] ?? 'MEDIUM'),
            'style_phrase' => (string) ($concept['style_phrase'] ?? ''),
            'unsafe_literal_interpretations' => (array) ($concept['unsafe_literal_interpretations'] ?? []),
            'category_label' => $envelope->categoryLabel,
            'category_group' => $envelope->categoryGroup,
            'post_language' => $kernel->language,
        ];
    }

    private function contentSeed(LocationSeoSuggestion $post): string
    {
        return implode(' ', array_filter([
            (string) $post->title,
            (string) $post->suggested_post_text,
            (string) $post->summary,
        ], fn (string $part): bool => trim($part) !== ''));
    }
}
