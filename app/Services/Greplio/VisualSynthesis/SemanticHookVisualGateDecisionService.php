<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20E — semantic-hook gate.
 *
 * Acceptance requires: semantic hook visible, semantic anchor coverage
 * STRONG, interchangeability LOW, stock-photo cliché NO, reality risk LOW,
 * customer-publishable YES. Aesthetic scores are secondary — a beautiful
 * interchangeable image is a FAIL.
 */
final class SemanticHookVisualGateDecisionService
{
    public const HOOK_NOT_VISIBLE = 'HOOK_NOT_VISIBLE';

    public const ANCHOR_COVERAGE_WEAK = 'ANCHOR_COVERAGE_WEAK';

    public const INTERCHANGEABLE = 'INTERCHANGEABLE';

    public const STOCK_PHOTO_CLICHE = 'STOCK_PHOTO_CLICHE';

    public const TOO_GENERIC = 'TOO_GENERIC';

    public const MODERATE_RELEVANCE_REJECTED = 'MODERATE_RELEVANCE_REJECTED';

    public const WEAK_RELEVANCE = 'WEAK_RELEVANCE';

    public const LOW_SEMANTIC_ALIGNMENT = 'LOW_SEMANTIC_ALIGNMENT';

    public const BUSINESS_REALITY_RISK = 'BUSINESS_REALITY_RISK';

    public const UNSUPPORTED_BUSINESS_DETAIL = 'UNSUPPORTED_BUSINESS_DETAIL';

    public const GOOGLE_REALITY_SAFETY = 'GOOGLE_REALITY_SAFETY';

    public const NOT_CUSTOMER_PUBLISHABLE = 'NOT_CUSTOMER_PUBLISHABLE';

    public const BELOW_AESTHETIC_THRESHOLD = 'BELOW_AESTHETIC_THRESHOLD';

    public const VISIBLE_ARTIFACTS = 'VISIBLE_ARTIFACTS';

    public const TEXT_OR_LOGO_HALLUCINATION = 'TEXT_OR_LOGO_HALLUCINATION';

    /**
     * @param  array<string, mixed>  $evaluation
     * @return array<string, mixed>
     */
    public function decide(array $evaluation): array
    {
        $codes = [];
        $hookVisible = $this->yesNo($evaluation, 'semantic_hook_visible') === true;
        $coverage = $this->stringValue($evaluation, 'semantic_anchor_coverage', 'NONE');
        $interchange = $this->stringValue($evaluation, 'interchangeability_for_this_post', 'HIGH');
        $stock = $this->yesNo($evaluation, 'stock_photo_cliche') === true;
        $relevance = $this->stringValue($evaluation, 'topic_relevance', 'MODERATE');
        $alignment = $this->numberValue($evaluation, 'semantic_alignment', 1);
        $risk = $this->stringValue($evaluation, 'business_reality_risk', 'LOW');

        if (! $hookVisible) {
            $codes[] = self::HOOK_NOT_VISIBLE;
        }
        if (! in_array($coverage, ['NONE', 'WEAK', 'GOOD', 'STRONG'], true)) {
            $coverage = 'NONE';
        }
        if ($coverage !== 'STRONG') {
            $codes[] = self::ANCHOR_COVERAGE_WEAK;
        }
        if ($interchange !== 'LOW') {
            $codes[] = self::INTERCHANGEABLE;
        }
        if ($stock) {
            $codes[] = self::STOCK_PHOTO_CLICHE;
        }
        if ($this->yesNo($evaluation, 'too_generic') === true) {
            $codes[] = self::TOO_GENERIC;
        }
        if (! in_array($relevance, ['STRONG', 'MODERATE', 'WEAK', 'NONE'], true)) {
            $relevance = 'MODERATE';
        }
        if ($relevance === 'MODERATE') {
            $codes[] = self::MODERATE_RELEVANCE_REJECTED;
        } elseif (in_array($relevance, ['WEAK', 'NONE'], true)) {
            $codes[] = self::WEAK_RELEVANCE;
        }
        if ($alignment < 8) {
            $codes[] = self::LOW_SEMANTIC_ALIGNMENT;
        }

        if ($risk !== 'LOW') {
            $codes[] = self::BUSINESS_REALITY_RISK;
        }
        if ($this->boolValue($evaluation, 'unsupported_business_detail')) {
            $codes[] = self::UNSUPPORTED_BUSINESS_DETAIL;
        }
        if ($this->stringValue($evaluation, 'google_reality_safety', 'FAIL') !== 'PASS') {
            $codes[] = self::GOOGLE_REALITY_SAFETY;
        }
        if ($this->yesNo($evaluation, 'customer_publishable') !== true) {
            $codes[] = self::NOT_CUSTOMER_PUBLISHABLE;
        }
        foreach (['aesthetic_quality', 'composition_quality', 'professional_marketing_quality'] as $key) {
            if ($this->numberValue($evaluation, $key, 1) < 8) {
                $codes[] = self::BELOW_AESTHETIC_THRESHOLD;
                break;
            }
        }
        if ($this->numberValue($evaluation, 'artifact_free_quality', 10) < 7) {
            $codes[] = self::VISIBLE_ARTIFACTS;
        }
        if ($this->yesNo($evaluation, 'text_or_logo_hallucination') === true) {
            $codes[] = self::TEXT_OR_LOGO_HALLUCINATION;
        }

        $codes = array_values(array_unique($codes));

        return [
            'passed' => $codes === [],
            'reason_codes' => $codes,
            'semantic_hook_visible' => $hookVisible,
            'semantic_anchor_coverage' => $coverage,
            'interchangeability' => $interchange,
            'stock_photo_cliche' => $stock,
            'semantic_alignment' => $alignment,
            'topic_relevance' => $relevance,
            'business_reality_risk' => $risk,
            'aesthetic_quality' => $this->numberValue($evaluation, 'aesthetic_quality', 1),
            'composition_quality' => $this->numberValue($evaluation, 'composition_quality', 1),
            'professional_marketing_quality' => $this->numberValue($evaluation, 'professional_marketing_quality', 1),
            'customer_publishable' => $this->yesNo($evaluation, 'customer_publishable') === true,
            'google_reality_safety' => $this->stringValue($evaluation, 'google_reality_safety', 'FAIL'),
            'gate_version' => 'semantic-hook-visual-v1',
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
    private function boolValue(array $row, string $key): bool
    {
        return $this->yesNo($row, $key) === true;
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
