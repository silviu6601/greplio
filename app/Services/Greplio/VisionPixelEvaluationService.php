<?php

namespace App\Services\Greplio;

/**
 * Actual-pixel evaluation wrapper with low-detail first pass and a
 * higher-detail second pass when generic signals are uncertain.
 */
class VisionPixelEvaluationService
{
    public function __construct(
        private readonly OpenAiPixelVisionEvaluator $evaluator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function evaluate(string $imagePath, string $topic): array
    {
        $low = $this->evaluator->evaluate($imagePath, $topic, 'low');
        $low['topic'] = $topic;
        $high = $this->needsHighDetail($low)
            ? $this->evaluator->evaluate($imagePath, $topic, 'high')
            : [];

        return [
            'low_detail' => $low,
            'high_detail' => $high,
            'high_detail_used' => $high !== [],
        ];
    }

    /**
     * @param  array<string, mixed>  $low
     */
    private function needsHighDetail(array $low): bool
    {
        $codes = array_map('strval', (array) ($low['reason_codes'] ?? []));

        return array_intersect($codes, ActualPixelRealityClassifier::UNCERTAIN_DETAIL_CODES) !== [];
    }
}
