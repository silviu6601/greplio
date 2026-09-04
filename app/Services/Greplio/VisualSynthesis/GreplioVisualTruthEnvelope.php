<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D truth envelope: what may and may not be depicted for one post.
 *
 * @param  array<int, string>  $verifiedBusinessFacts
 * @param  array<int, string>  $safeGenericFacts
 * @param  array<int, string>  $unsupportedBusinessDetails
 * @param  array<int, string>  $forbiddenRealityClaims
 * @param  array<int, string>  $allowedSpecificityLevels
 */
final class GreplioVisualTruthEnvelope
{
    public function __construct(
        public readonly string $categoryGroup,
        public readonly string $categoryLabel,
        public readonly array $verifiedBusinessFacts,
        public readonly array $safeGenericFacts,
        public readonly array $unsupportedBusinessDetails,
        public readonly array $forbiddenRealityClaims,
        public readonly array $allowedSpecificityLevels,
        public readonly bool $businessRealitySpecificAllowed,
        public readonly string $evidenceNote,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'CATEGORY_GROUP' => $this->categoryGroup,
            'CATEGORY_LABEL' => $this->categoryLabel,
            'VERIFIED_BUSINESS_FACTS' => $this->verifiedBusinessFacts,
            'SAFE_GENERIC_FACTS' => $this->safeGenericFacts,
            'UNSUPPORTED_BUSINESS_DETAILS' => $this->unsupportedBusinessDetails,
            'FORBIDDEN_REALITY_CLAIMS' => $this->forbiddenRealityClaims,
            'ALLOWED_SPECIFICITY_LEVELS' => $this->allowedSpecificityLevels,
            'BUSINESS_REALITY_SPECIFIC_ALLOWED' => $this->businessRealitySpecificAllowed,
            'EVIDENCE_NOTE' => $this->evidenceNote,
        ];
    }
}
