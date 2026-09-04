<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerator;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Step 20E — semantic-hook visual synthesis (progressive generation).
 *
 * Supersedes Step 20D selection logic while reusing its infrastructure:
 * semantic kernel -> truth envelope -> hook -> representation mode ->
 * 3 mode-diverse concepts -> gpt-image-2 (max 2) -> evidence-based pixel
 * judge -> semantic-hook gate.
 */
final class GreplioSemanticHookVisualSynthesisService
{
    public const MAX_GENERATIONS_PER_POST = 2;

    public function __construct(
        private readonly GreplioVisualSemanticKernelService $kernelService,
        private readonly GreplioVisualTruthEnvelopeService $envelopeService,
        private readonly GreplioBusinessVisualDnaService $dnaService,
        private readonly GreplioVisualSemanticHookService $hookService,
        private readonly GreplioVisualRepresentationModeService $modeService,
        private readonly GreplioVisualConceptPlanner $planner,
        private readonly GreplioSemanticHookPromptCompiler $compiler,
        private readonly GooglePostImageGenerator $generator,
        private readonly SemanticHookPixelJudge $judge,
        private readonly SemanticHookVisualGateDecisionService $gate,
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
        $hook = $this->hookService->hookFor($kernel, $envelope);
        $modePlan = $this->modeService->planFor($kernel, $envelope, $hook);
        $seed = abs(crc32($this->contentSeed($post)));
        $variantHint = $this->variantHintFor($post, $kernel);
        $plan = $this->planner->plan($kernel, $envelope, $dna, $seed, $variantHint);
        $concepts = array_values($plan['concepts']);
        $diversity = $plan['diversity'];

        if (! ($diversity['pass'] ?? false)) {
            return $this->result(
                status: 'failed',
                post: $post,
                kernel: $kernel,
                envelope: $envelope,
                dna: $dna,
                hook: $hook,
                modePlan: $modePlan,
                plan: $plan,
                reason: 'concept_diversity_failed:'.implode('; ', (array) ($diversity['reasons'] ?? [])),
            );
        }

        $eligible = array_values(array_filter($concepts, fn (VisualConcept $c): bool => ! $c->conceptTooGeneric));
        if ($eligible === []) {
            return $this->result(
                status: 'failed',
                post: $post,
                kernel: $kernel,
                envelope: $envelope,
                dna: $dna,
                hook: $hook,
                modePlan: $modePlan,
                plan: $plan,
                reason: 'all_concepts_too_generic',
            );
        }

        $attemptOrder = $this->attemptOrder($eligible, $modePlan['preferred']);
        $configured = $maxAttemptsOverride ?? (int) config('services.greplio.google_post_image_max_generations_per_post', self::MAX_GENERATIONS_PER_POST);
        $maxAttempts = min(self::MAX_GENERATIONS_PER_POST, max(1, $configured));
        $attempts = 0;
        $imagesGenerated = 0;
        $records = [];
        $lastDecision = null;

        foreach (array_slice($attemptOrder, 0, $maxAttempts) as $concept) {
            $prompt = $this->compiler->compile($kernel, $envelope, $dna, $hook, $concept);
            $attempts++;

            try {
                $image = $this->generator->generateWithPrompt($post, $prompt);
                $imagesGenerated++;
            } catch (Throwable $exception) {
                return $this->result(
                    status: 'failed_provider',
                    post: $post,
                    kernel: $kernel,
                    envelope: $envelope,
                    dna: $dna,
                    hook: $hook,
                    modePlan: $modePlan,
                    plan: $plan,
                    concept: $concept,
                    prompt: $prompt,
                    attempts: $attempts,
                    imagesGenerated: $imagesGenerated,
                    records: $records,
                    reason: 'image_provider:'.$exception->getMessage(),
                );
            }

            try {
                $evaluation = $this->judge->evaluate(
                    (string) Storage::disk('public')->path($image['path']),
                    $this->judgeContext($kernel, $envelope, $dna, $hook, $concept),
                );
                $decision = $this->gate->decide($evaluation);
            } catch (Throwable $exception) {
                Storage::disk('public')->delete($image['path']);

                return $this->result(
                    status: 'failed_judge',
                    post: $post,
                    kernel: $kernel,
                    envelope: $envelope,
                    dna: $dna,
                    hook: $hook,
                    modePlan: $modePlan,
                    plan: $plan,
                    concept: $concept,
                    prompt: $prompt,
                    attempts: $attempts,
                    imagesGenerated: $imagesGenerated,
                    records: $records,
                    reason: 'pixel_judge:'.$exception->getMessage(),
                );
            }

            $records[] = [
                'concept_id' => $concept->id,
                'representation_mode' => $concept->representationMode?->value,
                'unique_visual_idea' => $concept->uniqueVisualIdea,
                'prompt' => $prompt,
                'evaluation' => $evaluation,
                'decision' => $decision,
                'image_path' => $image['path'],
            ];

            if ($decision['passed']) {
                return $this->result(
                    status: 'accepted',
                    post: $post,
                    kernel: $kernel,
                    envelope: $envelope,
                    dna: $dna,
                    hook: $hook,
                    modePlan: $modePlan,
                    plan: $plan,
                    concept: $concept,
                    prompt: $prompt,
                    image: $image,
                    evaluation: $evaluation,
                    decision: $decision,
                    attempts: $attempts,
                    imagesGenerated: $imagesGenerated,
                    records: $records,
                    reason: 'semantic_hook_gate_passed',
                );
            }

            Storage::disk('public')->delete($image['path']);
            $lastDecision = $decision;
        }

        return $this->result(
            status: 'rejected',
            post: $post,
            kernel: $kernel,
            envelope: $envelope,
            dna: $dna,
            hook: $hook,
            modePlan: $modePlan,
            plan: $plan,
            attempts: $attempts,
            imagesGenerated: $imagesGenerated,
            records: $records,
            decision: $lastDecision,
            reason: 'all_semantic_hook_concepts_rejected',
        );
    }

    /**
     * @param  array<int, VisualConcept>  $concepts
     * @return array<int, VisualConcept>
     */
    private function attemptOrder(array $concepts, VisualRepresentationMode $preferred): array
    {
        usort($concepts, function (VisualConcept $a, VisualConcept $b) use ($preferred): int {
            $aPreferred = $a->representationMode === $preferred ? 1 : 0;
            $bPreferred = $b->representationMode === $preferred ? 1 : 0;
            if ($aPreferred !== $bPreferred) {
                return $bPreferred <=> $aPreferred;
            }

            return $b->totalScore <=> $a->totalScore;
        });

        return $concepts;
    }

    /**
     * @param  array<string, mixed>|null  $image
     * @param  array<string, mixed>|null  $decision
     * @param  array<string, mixed>|null  $evaluation
     * @param  array<int, array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    private function result(
        string $status,
        LocationSeoSuggestion $post,
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        GreplioVisualSemanticHook $hook,
        array $modePlan,
        array $plan,
        ?VisualConcept $concept = null,
        ?string $prompt = null,
        ?array $image = null,
        ?array $evaluation = null,
        ?array $decision = null,
        int $attempts = 0,
        int $imagesGenerated = 0,
        array $records = [],
        ?string $reason = null,
    ): array {
        return [
            'status' => $status,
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
            'visual_hook' => $hook->toArray(),
            'representation_mode_plan' => [
                'preferred' => $modePlan['preferred']->value,
                'ranked' => array_map(fn (VisualRepresentationMode $mode): string => $mode->value, $modePlan['ranked']),
                'reason' => $modePlan['reason'],
            ],
            'concepts' => array_map(fn (VisualConcept $c): array => $c->toArray(), array_values($plan['concepts'])),
            'ranked_ids' => array_map('strval', (array) ($plan['ranked_ids'] ?? [])),
            'diversity' => $plan['diversity'] ?? [],
            'selected_concept' => $concept?->toArray(),
            'unique_visual_idea' => $concept?->uniqueVisualIdea,
            'representation_mode' => $concept?->representationMode?->value,
            'prompt' => $prompt,
            'image' => $image,
            'gate' => $decision,
            'evaluation' => $evaluation,
            'evaluations' => $records,
            'reason' => $reason,
            'prepared_at' => now()->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function judgeContext(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        GreplioVisualSemanticHook $hook,
        VisualConcept $concept,
    ): array {
        return [
            'semantic_target' => $kernel->semanticTargetText(),
            'visual_hook' => $hook->primaryHook,
            'unique_visual_idea' => (string) ($concept->uniqueVisualIdea ?? $concept->title),
            'must_be_visible' => $hook->mustBeVisible,
            'must_not_dominate' => $hook->mustNotDominate,
            'representation_mode' => ($concept->representationMode ?? VisualRepresentationMode::PhotorealEditorial)->label(),
            'dna_phrase' => $dna->toPromptPhrase(),
            'category_label' => $envelope->categoryLabel,
            'category_group' => $envelope->categoryGroup,
            'unsupported_details' => $envelope->unsupportedBusinessDetails,
            'post_language' => $kernel->language,
        ];
    }

    private function variantHintFor(LocationSeoSuggestion $post, GreplioVisualSemanticKernel $kernel): string
    {
        if ($kernel->direction !== GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL
            && $kernel->direction !== GreplioVisualSemanticKernelService::DIRECTION_DINING_SOCIAL) {
            return '';
        }

        $text = mb_strtolower($this->contentSeed($post));
        if (preg_match('/skyline|rooftop|city|fare|cocktail|view of the|elevated|terasă|terasa/i', $text) === 1) {
            return 'city_evening';
        }
        if (preg_match('/service|staff|atmosphere|serviciu|personal|atmosfer|experience|experiență/i', $text) === 1) {
            return 'intimate_service';
        }

        return '';
    }

    private function contentSeed(LocationSeoSuggestion $post): string
    {
        return implode('|', array_filter([
            (string) $post->title,
            (string) $post->summary,
            (string) $post->suggested_post_text,
        ], fn (string $part): bool => trim($part) !== ''));
    }
}
