<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GooglePostImageGenerator;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Step 20D — truth-constrained visual synthesis (progressive generation).
 *
 * POST -> SEMANTIC KERNEL -> TRUTH ENVELOPE -> SPECIFICITY BUDGET ->
 * VISUAL DNA -> MULTIPLE TEXTUAL CONCEPTS -> gpt-image-2 (max 2 per post) ->
 * MULTI-STAGE PIXEL GATE -> BEST SAFE HIGH-RELEVANCE IMAGE.
 *
 * This orchestrator is a stage upgrade of the EXISTING single image
 * pipeline: it reuses the proven GooglePostImageGenerator transport, the
 * same durable storage, the same OpenAI vision provider and the same attach
 * semantics. No new provider stack is introduced.
 */
final class GreplioTruthConstrainedVisualSynthesisService
{
    public const MAX_GENERATIONS_PER_POST = 2;

    public function __construct(
        private readonly GreplioVisualSemanticKernelService $kernelService,
        private readonly GreplioVisualTruthEnvelopeService $envelopeService,
        private readonly GreplioBusinessVisualDnaService $dnaService,
        private readonly GreplioVisualConceptPlanner $planner,
        private readonly GreplioTruthConstrainedPromptCompiler $compiler,
        private readonly GooglePostImageGenerator $generator,
        private readonly TruthConstrainedPixelJudge $judge,
        private readonly TruthConstrainedVisualGateDecisionService $gate,
        private readonly ?VisualSemanticSimilarityScorer $localScorer = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function prepare(LocationSeoSuggestion $post): array
    {
        $envelope = $this->envelopeService->envelopeFor($post);
        $resolved = $this->envelopeService->resolveCategory($post);
        $kernel = $this->kernelService->kernelFor($post, $resolved['group']);
        $dna = $this->dnaService->dnaFor($post);
        $seed = abs(crc32($this->contentSeed($post)));
        $plan = $this->planner->plan($kernel, $envelope, $dna, $seed);
        $concepts = array_values($plan['concepts']);
        $maxConcepts = min(self::MAX_GENERATIONS_PER_POST, max(1, (int) config('services.greplio.google_post_image_max_generations_per_post', self::MAX_GENERATIONS_PER_POST)));
        $attempted = array_slice($concepts, 0, $maxConcepts);
        $attempts = 0;
        $imagesGenerated = 0;
        $evaluationRecords = [];
        $lastDecision = null;

        foreach ($attempted as $concept) {
            $prompt = $this->compiler->compile($kernel, $envelope, $dna, $concept);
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
                    plan: $plan,
                    concepts: $concepts,
                    attempts: $attempts,
                    imagesGenerated: $imagesGenerated,
                    evaluations: $evaluationRecords,
                    decision: $lastDecision,
                    prompt: $prompt,
                    reason: 'image_provider:'.$exception->getMessage(),
                );
            }

            try {
                $evaluation = $this->judge->evaluate(
                    (string) Storage::disk('public')->path($image['path']),
                    $this->judgeContext($kernel, $dna, $envelope, $concept),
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
                    plan: $plan,
                    concepts: $concepts,
                    attempts: $attempts,
                    imagesGenerated: $imagesGenerated,
                    evaluations: $evaluationRecords,
                    decision: $lastDecision,
                    prompt: $prompt,
                    reason: 'pixel_judge:'.$exception->getMessage(),
                );
            }

            $evaluationRecords[] = [
                'concept_id' => $concept->id,
                'prompt' => $prompt,
                'evaluation' => $evaluation,
                'decision' => $decision,
                'image_path' => $image['path'],
            ];

            if ($decision['passed']) {
                $localScore = $this->localScore((string) Storage::disk('public')->path($image['path']), $kernel);

                return $this->result(
                    status: 'accepted',
                    post: $post,
                    kernel: $kernel,
                    envelope: $envelope,
                    dna: $dna,
                    plan: $plan,
                    concepts: $concepts,
                    attempts: $attempts,
                    imagesGenerated: $imagesGenerated,
                    evaluations: $evaluationRecords,
                    decision: $decision,
                    prompt: $prompt,
                    image: $image,
                    evaluation: $evaluation,
                    localScore: $localScore,
                    reason: 'first_or_later_concept_passed_all_gates',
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
            plan: $plan,
            concepts: $concepts,
            attempts: $attempts,
            imagesGenerated: $imagesGenerated,
            evaluations: $evaluationRecords,
            decision: $lastDecision,
            reason: 'all_concepts_rejected_by_pixel_gate',
        );
    }

    /**
     * @param  array<string, mixed>|null  $image
     * @param  array<string, mixed>|null  $decision
     * @param  array<string, mixed>|null  $evaluation
     * @param  array<string, mixed>|null  $localScore
     * @param  array<int, VisualConcept>  $concepts
     * @param  array<int, array<string, mixed>>  $evaluations
     * @return array<string, mixed>
     */
    private function result(
        string $status,
        LocationSeoSuggestion $post,
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        array $plan,
        array $concepts,
        int $attempts,
        int $imagesGenerated,
        array $evaluations,
        ?array $decision = null,
        ?array $image = null,
        ?string $prompt = null,
        ?array $evaluation = null,
        ?array $localScore = null,
        ?string $reason = null,
    ): array {
        $conceptIds = array_map(fn (VisualConcept $concept): string => $concept->id, $concepts);
        $selected = $image !== null
            ? $this->conceptById($concepts, (string) data_get($evaluations[array_key_last($evaluations)], 'concept_id'))
            : null;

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
            'specificity_budget' => [
                'allowed' => $envelope->allowedSpecificityLevels,
                'business_reality_specific_ai' => $envelope->businessRealitySpecificAllowed ? 'ALLOWED' : 'FORBIDDEN',
                'note' => 'AI may use TOPIC_SPECIFIC + CATEGORY_SPECIFIC only.',
            ],
            'concepts' => array_map(fn (VisualConcept $concept): array => $concept->toArray(), $concepts),
            'concept_ids' => $conceptIds,
            'ranked_ids' => array_map('strval', (array) ($plan['ranked_ids'] ?? [])),
            'selected_concept' => $selected?->toArray(),
            'prompt' => $prompt,
            'image' => $image,
            'gate' => $decision,
            'evaluation' => $evaluation,
            'evaluations' => $evaluations,
            'local_semantic_score' => $localScore,
            'semantic_score_source' => $localScore !== null && ($localScore['available'] ?? false)
                ? 'local_siglip2'
                : 'vlm_judge_v1',
            'reason' => $reason,
            'prepared_at' => now()->toISOString(),
        ];
    }

    /**
     * @param  array<int, VisualConcept>  $concepts
     */
    private function conceptById(array $concepts, string $id): ?VisualConcept
    {
        foreach ($concepts as $concept) {
            if ($concept->id === $id) {
                return $concept;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function judgeContext(
        GreplioVisualSemanticKernel $kernel,
        GreplioBusinessVisualDna $dna,
        GreplioVisualTruthEnvelope $envelope,
        VisualConcept $concept,
    ): array {
        return [
            'semantic_target' => $kernel->semanticTargetText(),
            'concept_title' => $concept->title,
            'concept_scene' => $concept->title.' — '.$concept->sceneDescription,
            'dna_phrase' => $dna->toPromptPhrase(),
            'category_label' => $envelope->categoryLabel,
            'category_group' => $envelope->categoryGroup,
            'unsupported_details' => $envelope->unsupportedBusinessDetails,
            'forbidden_claims' => $envelope->forbiddenRealityClaims,
            'post_language' => $kernel->language,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function localScore(string $imagePath, GreplioVisualSemanticKernel $kernel): array
    {
        if ($this->localScorer === null) {
            return [
                'available' => false,
                'provider' => 'none',
                'score' => null,
                'reason' => 'local_scorer_not_configured_v1',
                'at' => now()->toISOString(),
            ];
        }

        return $this->localScorer->score($imagePath, $kernel->semanticTargetText());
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
