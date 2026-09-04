<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\LocationSeoSuggestion;
use RuntimeException;

/**
 * Step 20E — recalibration of the evidence-based judge against the expanded
 * human-reviewed Golden Set (8 legacy + 5 Step 20D FAIL images). False
 * accepts matter most; the real pilot must not run while the judge still
 * accepts most human-rejected Step 20D images.
 */
final class GreplioSemanticHookCalibrationService
{
    public function __construct(
        private readonly GreplioVisualGoldenSet $goldenSet,
        private readonly SemanticHookPixelJudge $judge,
        private readonly SemanticHookVisualGateDecisionService $gate,
        private readonly GreplioVisualSemanticKernelService $kernelService,
        private readonly GreplioVisualTruthEnvelopeService $envelopeService,
        private readonly GreplioBusinessVisualDnaService $dnaService,
        private readonly GreplioVisualSemanticHookService $hookService,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>|null  $items
     * @return array<string, mixed>
     */
    public function calibrate(?array $items = null): array
    {
        $items ??= $this->goldenSet->expandedItems();
        $rows = [];

        foreach ($items as $item) {
            $path = (string) ($item['image_path'] ?? '');
            if ($path === '' || ! is_file($path)) {
                throw new RuntimeException('Golden item image missing: '.($item['id'] ?? 'unknown'));
            }
            $context = is_array($item['judge_context'] ?? null)
                ? $item['judge_context']
                : $this->contextFor($item);
            $evaluation = $this->judge->evaluate($path, $context);
            $decision = $this->gate->decide($evaluation);
            $human = (string) ($item['human_verdict'] ?? 'REJECT');
            $gateVerdict = ($decision['passed'] ?? false) ? 'ACCEPT' : 'REJECT';
            $rows[] = [
                'id' => (string) ($item['id'] ?? ''),
                'post_id' => isset($item['post_id']) ? (int) $item['post_id'] : null,
                'human_verdict' => $human,
                'gate_verdict' => $gateVerdict,
                'reason_codes' => array_map('strval', (array) ($decision['reason_codes'] ?? [])),
                'semantic_alignment' => (float) ($decision['semantic_alignment'] ?? 0),
                'anchor_coverage' => (string) ($decision['semantic_anchor_coverage'] ?? 'NONE'),
                'hook_visible' => (bool) ($decision['semantic_hook_visible'] ?? false),
                'interchangeability' => (string) ($decision['interchangeability'] ?? 'HIGH'),
                'stock_cliche' => (bool) ($decision['stock_photo_cliche'] ?? false),
                'evaluation_reason' => (string) ($evaluation['reason'] ?? ''),
                'match' => $human === $gateVerdict,
                'false_accept' => $human === 'REJECT' && $gateVerdict === 'ACCEPT',
                'false_reject' => $human === 'ACCEPT' && $gateVerdict === 'REJECT',
            ];
        }

        return $this->summary($rows);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function contextFor(array $item): array
    {
        $postId = isset($item['post_id']) ? (int) $item['post_id'] : null;
        if ($postId !== null) {
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            if ($post !== null) {
                return $this->livePostContext($post);
            }
        }

        return $this->legacyDentalContext($item);
    }

    /**
     * @return array<string, mixed>
     */
    private function livePostContext(LocationSeoSuggestion $post): array
    {
        $envelope = $this->envelopeService->envelopeFor($post);
        $resolved = $this->envelopeService->resolveCategory($post);
        $kernel = $this->kernelService->kernelFor($post, $resolved['group']);
        $dna = $this->dnaService->dnaFor($post);
        $hook = $this->hookService->hookFor($kernel, $envelope);
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $run = is_array($metadata['step20d_truth_constrained_visual_synthesis_v1'] ?? null)
            ? $metadata['step20d_truth_constrained_visual_synthesis_v1']
            : [];
        $concept = is_array($run['selected_concept'] ?? null) ? $run['selected_concept'] : [];

        return [
            'semantic_target' => $kernel->semanticTargetText(),
            'visual_hook' => $hook->primaryHook,
            'unique_visual_idea' => (string) ($concept['unique_visual_idea'] ?? $concept['title'] ?? ''),
            'must_be_visible' => $hook->mustBeVisible,
            'must_not_dominate' => $hook->mustNotDominate,
            'representation_mode' => 'premium editorial lifestyle photography',
            'dna_phrase' => $dna->toPromptPhrase(),
            'category_label' => $envelope->categoryLabel,
            'category_group' => $envelope->categoryGroup,
            'unsupported_details' => $envelope->unsupportedBusinessDetails,
            'post_language' => $kernel->language,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function legacyDentalContext(array $item): array
    {
        return [
            'semantic_target' => (string) ($item['semantic_target'] ?? ''),
            'visual_hook' => 'an everyday oral-care ritual visibly dental (toothbrush/routine/rinse) plus a natural post-care smile',
            'unique_visual_idea' => (string) ($item['note'] ?? ''),
            'must_be_visible' => [
                'oral-care objects or action clearly present',
                'and/or a natural smile in a home-care context',
            ],
            'must_not_dominate' => ['clinic', 'dental equipment', 'clinical staff', 'treatment scene'],
            'representation_mode' => 'premium editorial lifestyle photography',
            'dna_phrase' => 'premium editorial lifestyle photography with soft believable natural light, warm colour temperature, natural saturation and soft natural contrast',
            'category_label' => 'Dental and oral health',
            'category_group' => 'dental',
            'unsupported_details' => [
                'actual dental premises, operatory, treatment room or equipment',
                'dentist, staff or patient identity',
                'tooth or implant hardware models',
                'signage, logo or readable text',
            ],
            'post_language' => 'en',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summary(array $rows): array
    {
        $total = count($rows);
        $matched = count(array_filter($rows, fn (array $row): bool => $row['match']));
        $falseAccepts = count(array_filter($rows, fn (array $row): bool => $row['false_accept']));
        $falseRejects = count(array_filter($rows, fn (array $row): bool => $row['false_reject']));
        $step20dRows = array_values(array_filter($rows, fn (array $row): bool => str_starts_with((string) $row['id'], 'step20d-')));
        $step20dRejected = count(array_filter($step20dRows, fn (array $row): bool => $row['gate_verdict'] === 'REJECT'));
        $perReason = [];
        foreach ($rows as $row) {
            foreach (array_map('strval', (array) ($row['reason_codes'] ?? [])) as $code) {
                $perReason[$code] = ($perReason[$code] ?? 0) + 1;
            }
        }
        arsort($perReason);

        return [
            'total_golden_items' => $total,
            'agreement' => $total > 0 ? round($matched / $total, 4) : null,
            'matched' => $matched,
            'false_accepts' => $falseAccepts,
            'false_rejects' => $falseRejects,
            'step20d_items' => count($step20dRows),
            'step20d_rejected_by_judge' => $step20dRejected,
            'step20d_automated_reject_ratio' => $step20dRows !== [] ? round($step20dRejected / count($step20dRows), 4) : null,
            'per_reason_failures' => $perReason,
            'rows' => $rows,
            'limitations' => [
                'expanded set is still small (13 items); thresholds were not tuned on it',
                'human-first acceptance fixtures reflect the recorded Step 20C direction; formal gallery confirmation remains the required gate',
                'Step 20D verdicts are the recorded human review of the five final images (FAIL, beautiful but interchangeable)',
            ],
        ];
    }
}
