<?php

namespace App\Services\Greplio;

/**
 * Acceptance decision from actual pixels: an image may be accepted only when
 * business-reality risk is LOW and topic relevance is sufficiently strong.
 */
class VisualPixelDecisionService
{
    public function __construct(
        private readonly ?ActualPixelRealityClassifier $classifier = null,
    ) {}

    /**
     * @param  array<string, mixed>  $evaluation
     * @return array{passed: bool, reason_codes: array<int, string>, topic_relevance: string, business_reality_risk: string}
     */
    public function decide(array $evaluation): array
    {
        $low = $evaluation['low_detail'] ?? [];
        $classifier = $this->classifier ?? new ActualPixelRealityClassifier;
        $reasonCodes = $classifier->reasonCodes($low);

        return [
            'passed' => $reasonCodes === [],
            'reason_codes' => $reasonCodes,
            'topic_relevance' => $classifier->topicRelevance($low),
            'business_reality_risk' => $classifier->businessRealityRisk($low),
        ];
    }
}
