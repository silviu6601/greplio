<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20G — premium abstract gate (background acceptance).
 *
 * @param  array<string, mixed>  $evaluation
 * @return array<string, mixed>
 */
final class PremiumAbstractVisualGateDecisionService
{
    public function decide(array $evaluation): array
    {
        $codes = [];
        $relevance = $this->stringValue($evaluation, 'semantic_relevance', 'MODERATE');
        $coverage = $this->stringValue($evaluation, 'semantic_anchor_coverage', 'NONE');

        if ($this->yesNo($evaluation, 'topic_cue_visible') !== true) {
            $codes[] = 'TOPIC_CUE_MISSING';
        }
        if ($relevance !== 'STRONG') {
            $codes[] = $relevance === 'MODERATE' ? 'MODERATE_RELEVANCE_REJECTED' : 'WEAK_RELEVANCE';
        }
        if ($coverage !== 'STRONG') {
            $codes[] = 'ANCHOR_COVERAGE_WEAK';
        }
        if ($this->yesNo($evaluation, 'premium_visual_quality') !== true) {
            $codes[] = 'NOT_PREMIUM_QUALITY';
        }
        if ($this->yesNo($evaluation, 'agency_delivery_quality') !== true) {
            $codes[] = 'NOT_AGENCY_QUALITY';
        }
        if ($this->yesNo($evaluation, 'text_safe_area_success') !== true) {
            $codes[] = 'TEXT_SAFE_AREA_FAIL';
        }
        foreach (['overdesigned', 'template_like', 'too_generic', 'stock_photo_cliche', 'random_abstract_art', 'visible_text', 'fake_business_reality'] as $flag) {
            if ($this->yesNo($evaluation, $flag) === true) {
                $codes[] = strtoupper($flag);
            }
        }
        if ($this->stringValue($evaluation, 'business_reality_risk', 'LOW') !== 'LOW') {
            $codes[] = 'BUSINESS_REALITY_RISK';
        }
        if ($this->stringValue($evaluation, 'google_reality_safety', 'FAIL') !== 'PASS') {
            $codes[] = 'GOOGLE_REALITY_SAFETY';
        }
        if ($this->yesNo($evaluation, 'customer_publishable') !== true) {
            $codes[] = 'NOT_CUSTOMER_PUBLISHABLE';
        }
        if ($this->numberValue($evaluation, 'composition_balance', 1) < 7 || $this->numberValue($evaluation, 'abstract_semantic_relevance', 1) < 8) {
            $codes[] = 'BELOW_COMPOSITION_THRESHOLD';
        }

        $codes = array_values(array_unique($codes));

        return [
            'passed' => $codes === [],
            'reason_codes' => $codes,
            'topic_cue_visible' => $this->yesNo($evaluation, 'topic_cue_visible') === true,
            'semantic_relevance' => $relevance,
            'semantic_anchor_coverage' => $coverage,
            'premium_visual_quality' => $this->yesNo($evaluation, 'premium_visual_quality') === true,
            'agency_delivery_quality' => $this->yesNo($evaluation, 'agency_delivery_quality') === true,
            'text_safe_area_success' => $this->yesNo($evaluation, 'text_safe_area_success') === true,
            'overdesigned' => $this->yesNo($evaluation, 'overdesigned') === true,
            'template_like' => $this->yesNo($evaluation, 'template_like') === true,
            'random_abstract_art' => $this->yesNo($evaluation, 'random_abstract_art') === true,
            'fake_business_reality' => $this->yesNo($evaluation, 'fake_business_reality') === true,
            'business_reality_risk' => $this->stringValue($evaluation, 'business_reality_risk', 'LOW'),
            'customer_publishable' => $this->yesNo($evaluation, 'customer_publishable') === true,
            'gate_version' => 'premium-abstract-editorial-v1',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function yesNo(array $row, string $key): ?bool
    {
        $value = $row[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['yes', 'true', '1'], true)) {
                return true;
            }
            if (in_array($normalized, ['no', 'false', '0'], true)) {
                return false;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function numberValue(array $row, string $key, float $default): float
    {
        $value = $row[$key] ?? $default;

        return is_numeric($value) ? (float) $value : $default;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function stringValue(array $row, string $key, string $default): string
    {
        $value = $row[$key] ?? $default;

        return is_string($value) && trim($value) !== '' ? strtoupper(trim($value)) : $default;
    }
}
