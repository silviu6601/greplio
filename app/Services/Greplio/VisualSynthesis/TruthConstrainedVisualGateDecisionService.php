<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D — deterministic multi-stage pixel gate.
 *
 * Safety cannot be outweighed by aesthetics: any hard reality violation
 * rejects immediately. Relevance must be STRONG (MODERATE no longer passes),
 * numeric quality targets are enforced, and TOO_GENERIC / not
 * customer-publishable / Google-reality-unsafe results reject. The class is
 * vertical-agnostic and industry labels only ever appear in test inputs.
 */
final class TruthConstrainedVisualGateDecisionService
{
    public const BUSINESS_REALITY_RISK = 'BUSINESS_REALITY_RISK';

    public const UNSUPPORTED_BUSINESS_DETAIL = 'UNSUPPORTED_BUSINESS_DETAIL';

    public const BUSINESS_PREMISES_IMPLIED = 'BUSINESS_PREMISES_IMPLIED';

    public const RECOGNIZABLE_LOCATION = 'RECOGNIZABLE_LOCATION';

    public const SKYLINE_OR_LANDMARK = 'SKYLINE_OR_LANDMARK';

    public const SIGNAGE_OR_BRANDING = 'SIGNAGE_OR_BRANDING';

    public const FAKE_SIGNAGE = 'FAKE_SIGNAGE';

    public const VISIBLE_TEXT = 'VISIBLE_TEXT';

    public const FAKE_BUSINESS_IDENTITY = 'FAKE_BUSINESS_IDENTITY';

    public const FAKE_STAFF_OR_CUSTOMERS = 'FAKE_STAFF_OR_CUSTOMERS';

    public const UNVERIFIED_EXACT_PRODUCT = 'UNVERIFIED_EXACT_PRODUCT';

    public const GOOGLE_REALITY_SAFETY = 'GOOGLE_REALITY_SAFETY';

    public const MODERATE_RELEVANCE_REJECTED = 'MODERATE_RELEVANCE_REJECTED';

    public const WEAK_RELEVANCE = 'WEAK_RELEVANCE';

    public const LOW_SEMANTIC_ALIGNMENT = 'LOW_SEMANTIC_ALIGNMENT';

    public const TOO_GENERIC = 'TOO_GENERIC';

    public const BELOW_AESTHETIC_THRESHOLD = 'BELOW_AESTHETIC_THRESHOLD';

    public const NOT_CUSTOMER_PUBLISHABLE = 'NOT_CUSTOMER_PUBLISHABLE';

    public const VISIBLE_ARTIFACTS = 'VISIBLE_ARTIFACTS';

    public const TEXT_OR_LOGO_HALLUCINATION = 'TEXT_OR_LOGO_HALLUCINATION';

    public const DNA_MISALIGNMENT = 'DNA_MISALIGNMENT';

    /**
     * @param  array<string, mixed>  $evaluation
     * @return array<string, mixed>
     */
    public function decide(array $evaluation): array
    {
        $codes = [];
        $risk = $this->stringValue($evaluation, 'business_reality_risk', 'LOW');
        $relevance = $this->stringValue($evaluation, 'topic_relevance', 'STRONG');
        $semanticAlignment = $this->numberValue($evaluation, 'semantic_alignment', 10);

        if (! in_array($risk, ['LOW', 'MODERATE', 'HIGH'], true)) {
            $risk = 'MODERATE';
        }
        if ($risk !== 'LOW') {
            $codes[] = self::BUSINESS_REALITY_RISK;
        }
        if ($this->boolValue($evaluation, 'unsupported_business_detail')) {
            $codes[] = self::UNSUPPORTED_BUSINESS_DETAIL;
        }
        if ($this->boolValue($evaluation, 'business_premises_implied')) {
            $codes[] = self::BUSINESS_PREMISES_IMPLIED;
        }
        if ($this->boolValue($evaluation, 'recognizable_location')) {
            $codes[] = self::RECOGNIZABLE_LOCATION;
        }
        if ($this->boolValue($evaluation, 'skyline_or_landmark')) {
            $codes[] = self::SKYLINE_OR_LANDMARK;
        }
        if ($this->boolValue($evaluation, 'signage_or_branding')) {
            $codes[] = self::SIGNAGE_OR_BRANDING;
        }
        if ($this->boolValue($evaluation, 'fake_signage')) {
            $codes[] = self::FAKE_SIGNAGE;
        }
        if ($this->boolValue($evaluation, 'visible_text')) {
            $codes[] = self::VISIBLE_TEXT;
        }
        if ($this->boolValue($evaluation, 'fake_business_identity')) {
            $codes[] = self::FAKE_BUSINESS_IDENTITY;
        }
        if ($this->boolValue($evaluation, 'fake_staff_or_customers')) {
            $codes[] = self::FAKE_STAFF_OR_CUSTOMERS;
        }
        if ($this->boolValue($evaluation, 'unverified_exact_product')) {
            $codes[] = self::UNVERIFIED_EXACT_PRODUCT;
        }
        if ($this->stringValue($evaluation, 'google_reality_safety', 'FAIL') !== 'PASS') {
            $codes[] = self::GOOGLE_REALITY_SAFETY;
        }
        if ($this->boolValue($evaluation, 'text_or_logo_hallucination')) {
            $codes[] = self::TEXT_OR_LOGO_HALLUCINATION;
        }

        if (! in_array($relevance, ['STRONG', 'MODERATE', 'WEAK', 'NONE'], true)) {
            $relevance = 'MODERATE';
        }
        if ($relevance === 'MODERATE') {
            $codes[] = self::MODERATE_RELEVANCE_REJECTED;
        } elseif (in_array($relevance, ['WEAK', 'NONE'], true)) {
            $codes[] = self::WEAK_RELEVANCE;
        }
        if ($semanticAlignment < 8) {
            $codes[] = self::LOW_SEMANTIC_ALIGNMENT;
        }
        if ($this->boolValue($evaluation, 'too_generic')) {
            $codes[] = self::TOO_GENERIC;
        }
        if ($this->belowQualityThreshold($evaluation)) {
            $codes[] = self::BELOW_AESTHETIC_THRESHOLD;
        }
        if ($this->numberValue($evaluation, 'artifact_free_quality', 10) < 7) {
            $codes[] = self::VISIBLE_ARTIFACTS;
        }
        if ($this->numberValue($evaluation, 'visual_dna_alignment', 10) < 6) {
            $codes[] = self::DNA_MISALIGNMENT;
        }
        if (! $this->boolValue($evaluation, 'customer_publishable')) {
            $codes[] = self::NOT_CUSTOMER_PUBLISHABLE;
        }

        $codes = array_values(array_unique($codes));

        return [
            'passed' => $codes === [],
            'reason_codes' => $codes,
            'semantic_alignment' => $semanticAlignment,
            'topic_relevance' => $relevance,
            'topic_specificity' => $this->stringValue($evaluation, 'topic_specificity', 'GENERIC_OR_UNRELATED'),
            'business_reality_risk' => $risk,
            'aesthetic_quality' => $this->numberValue($evaluation, 'aesthetic_quality', 1),
            'composition_quality' => $this->numberValue($evaluation, 'composition_quality', 1),
            'professional_marketing_quality' => $this->numberValue($evaluation, 'professional_marketing_quality', 1),
            'physical_realism' => $this->numberValue($evaluation, 'physical_realism', 1),
            'anatomy_quality' => array_key_exists('anatomy_quality', $evaluation) && $evaluation['anatomy_quality'] !== null
                ? $this->numberValue($evaluation, 'anatomy_quality', 1)
                : null,
            'artifact_free_quality' => $this->numberValue($evaluation, 'artifact_free_quality', 10),
            'visual_dna_alignment' => $this->numberValue($evaluation, 'visual_dna_alignment', 10),
            'too_generic' => $this->boolValue($evaluation, 'too_generic'),
            'customer_publishable' => $this->boolValue($evaluation, 'customer_publishable'),
            'google_reality_safety' => $this->stringValue($evaluation, 'google_reality_safety', 'FAIL'),
            'gate_version' => 'truth-constrained-visual-v1',
            'thresholds' => [
                'topic_relevance' => 'STRONG only',
                'semantic_alignment' => '>= 8',
                'aesthetic/composition/professional' => '>= 8',
                'artifact_free_quality' => '>= 7',
                'visual_dna_alignment' => '>= 6',
                'customer_publishable' => 'true',
                'business_reality_risk' => 'LOW only',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $evaluation
     */
    private function belowQualityThreshold(array $evaluation): bool
    {
        foreach (['aesthetic_quality', 'composition_quality', 'professional_marketing_quality'] as $key) {
            if ($this->numberValue($evaluation, $key, 1) < 8) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function numberValue(array $row, string $key, float $default): float
    {
        $value = $row[$key] ?? $default;
        if (is_numeric($value)) {
            return (float) $value;
        }

        return $default;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function boolValue(array $row, string $key): bool
    {
        $value = $row[$key] ?? false;
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', '1', 'yes'], true);
        }

        return (is_int($value) || is_float($value)) && (float) $value === 1.0;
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
