<?php

namespace App\Services\Greplio\VisualSynthesis;

use RuntimeException;

/**
 * Step 20D — Golden Set calibration.
 *
 * Two modes:
 *  1. decideFromEvaluations() — decision-layer agreement from stored/fixture
 *     judge outputs (deterministic, offline).
 *  2. calibrateWithPixels() — runs the real VLM judge + gate against the
 *     human-reviewed Golden Set images and reports human/evaluator agreement,
 *     false accepts and false rejects.
 *
 * Sample size is small; limitations are always returned with the result and
 * thresholds are never re-tuned on five examples alone.
 */
final class GreplioVisualCalibrationService
{
    public function __construct(
        private readonly GreplioVisualGoldenSet $goldenSet,
        private readonly TruthConstrainedPixelJudge $judge,
        private readonly TruthConstrainedVisualGateDecisionService $gate,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>|null  $items
     * @return array<string, mixed>
     */
    public function calibrateWithPixels(?array $items = null): array
    {
        $items ??= $this->goldenSet->items();
        $rows = [];

        foreach ($items as $item) {
            $path = (string) ($item['image_path'] ?? '');
            if ($path === '' || ! is_file($path)) {
                throw new RuntimeException('Golden item image missing: '.($item['id'] ?? 'unknown'));
            }

            $evaluation = $this->judge->evaluate($path, $this->contextFor($item));
            $decision = $this->gate->decide($evaluation);
            $rows[] = $this->rowFor($item, $decision, $evaluation);
        }

        return $this->summary($rows);
    }

    /**
     * Decision-layer calibration (offline, no provider call).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function decideFromEvaluations(array $items): array
    {
        $rows = [];

        foreach ($items as $item) {
            $decision = $this->gate->decide((array) ($item['evaluation'] ?? []));
            $rows[] = $this->rowFor($item, $decision, (array) ($item['evaluation'] ?? []));
        }

        return $this->summary($rows);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $evaluation
     * @return array<string, mixed>
     */
    private function rowFor(array $item, array $decision, array $evaluation): array
    {
        $human = (string) ($item['human_verdict'] ?? 'REJECT');
        $gate = ($decision['passed'] ?? false) ? 'ACCEPT' : 'REJECT';

        return [
            'id' => (string) ($item['id'] ?? ''),
            'human_verdict' => $human,
            'gate_verdict' => $gate,
            'reason_codes' => array_map('strval', (array) ($decision['reason_codes'] ?? [])),
            'semantic_alignment' => (float) ($decision['semantic_alignment'] ?? 0),
            'business_reality_risk' => (string) ($decision['business_reality_risk'] ?? 'LOW'),
            'evaluation_reason' => (string) ($evaluation['reason'] ?? ''),
            'match' => $human === $gate,
            'false_accept' => $human === 'REJECT' && $gate === 'ACCEPT',
            'false_reject' => $human === 'ACCEPT' && $gate === 'REJECT',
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
        $perReason = [];

        foreach ($rows as $row) {
            foreach (array_map('strval', (array) ($row['reason_codes'] ?? [])) as $code) {
                $perReason[$code] = ($perReason[$code] ?? 0) + 1;
            }
        }
        arsort($perReason);

        return [
            'golden_items' => $total,
            'human_evaluator_agreement' => $total > 0 ? round($matched / $total, 4) : null,
            'matched' => $matched,
            'false_accepts' => $falseAccepts,
            'false_rejects' => $falseRejects,
            'per_reason_failures' => $perReason,
            'rows' => $rows,
            'limitations' => [
                'small sample (8 golden items) — thresholds not tuned on this sample',
                'human-first acceptance fixture reflects the recorded Step 20C human-first direction; formal gallery confirmation remains pending in earlier docs',
                'agreement measures the V1 judge/gate against recorded human outcomes; failures are reported, not hidden',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function contextFor(array $item): array
    {
        return [
            'semantic_target' => (string) ($item['semantic_target'] ?? ''),
            'concept_title' => (string) ($item['scenario'] ?? ''),
            'concept_scene' => (string) ($item['scenario'] ?? '').' — '.($item['note'] ?? ''),
            'dna_phrase' => 'premium editorial lifestyle photography with soft believable natural light, warm colour temperature, natural saturation and soft natural contrast',
            'category_label' => 'Dental and oral health',
            'category_group' => 'dental',
            'unsupported_details' => [
                'actual dental premises, operatory, treatment room or equipment',
                'dentist, staff or patient identity',
                'tooth or implant hardware models',
                'signage, logo or readable text',
            ],
            'forbidden_claims' => [
                'depiction of a real clinic or treatment scene',
                'before/after or guaranteed-result claims',
            ],
            'post_language' => 'en',
        ];
    }
}
