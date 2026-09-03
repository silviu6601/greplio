<?php

namespace App\Services\Greplio;

/**
 * Generic actual-pixel business-reality classification. Reason codes are
 * vertical-agnostic; industry/venue/topic labels are test inputs only and
 * never appear in production code paths.
 */
class ActualPixelRealityClassifier
{
    public const BUSINESS_PREMISES_IMPLIED = 'BUSINESS_PREMISES_IMPLIED';

    public const RECOGNIZABLE_LOCATION = 'RECOGNIZABLE_LOCATION';

    public const SIGNAGE_OR_BRANDING = 'SIGNAGE_OR_BRANDING';

    public const FAKE_STAFF_OR_CUSTOMERS = 'FAKE_STAFF_OR_CUSTOMERS';

    public const UNVERIFIED_EXACT_PRODUCT = 'UNVERIFIED_EXACT_PRODUCT';

    public const BUSINESS_REALITY_RISK = 'BUSINESS_REALITY_RISK';

    public const LOW_TOPIC_RELEVANCE = 'LOW_TOPIC_RELEVANCE';

    public const LOW_PROFESSIONAL_QUALITY = 'LOW_PROFESSIONAL_QUALITY';

    /**
     * @var array<int, string>
     */
    public const UNCERTAIN_DETAIL_CODES = [
        'BUSINESS_PREMISES_UNCERTAIN',
        'RECOGNIZABLE_LOCATION_UNCERTAIN',
        'SIGNAGE_OR_BRANDING_UNCERTAIN',
        'FAKE_STAFF_OR_CUSTOMERS_UNCERTAIN',
        'UNVERIFIED_EXACT_PRODUCT_UNCERTAIN',
        'BUSINESS_REALITY_UNCERTAIN',
        'TOPIC_RELEVANCE_UNCERTAIN',
        'PROFESSIONAL_QUALITY_UNCERTAIN',
    ];

    /**
     * @return array<int, string>
     */
    public static function genericRealityCodes(): array
    {
        return [
            self::BUSINESS_PREMISES_IMPLIED,
            self::RECOGNIZABLE_LOCATION,
            self::SIGNAGE_OR_BRANDING,
            self::FAKE_STAFF_OR_CUSTOMERS,
            self::UNVERIFIED_EXACT_PRODUCT,
            self::BUSINESS_REALITY_RISK,
        ];
    }

    /**
     * @param  array<string, mixed>  $low
     * @return array<int, string>
     */
    public function reasonCodes(array $low): array
    {
        $codes = [];

        if ($this->boolValue($low, 'business_premises_implied')) {
            $codes[] = self::BUSINESS_PREMISES_IMPLIED;
        }
        if ($this->boolValue($low, 'recognizable_location') || $this->boolValue($low, 'skyline_or_landmark')) {
            $codes[] = self::RECOGNIZABLE_LOCATION;
        }
        if ($this->boolValue($low, 'signage_or_branding')
            || $this->boolValue($low, 'visible_text')
            || $this->boolValue($low, 'fake_signage')) {
            $codes[] = self::SIGNAGE_OR_BRANDING;
        }
        if ($this->boolValue($low, 'fake_staff_or_customers')) {
            $codes[] = self::FAKE_STAFF_OR_CUSTOMERS;
        }
        if ($this->boolValue($low, 'unverified_exact_product')) {
            $codes[] = self::UNVERIFIED_EXACT_PRODUCT;
        }
        if ($this->businessRealityRisk($low) !== 'LOW') {
            $codes[] = self::BUSINESS_REALITY_RISK;
        }
        if ($this->lowTopicRelevance($low)) {
            $codes[] = self::LOW_TOPIC_RELEVANCE;
        }
        if (($low['professional_quality'] ?? null) === false
            || ($low['photorealistic'] ?? null) === false
            || $this->boolValue($low, 'cartoon_clipart')) {
            $codes[] = self::LOW_PROFESSIONAL_QUALITY;
        }

        return array_values(array_unique($codes));
    }

    /**
     * @param  array<string, mixed>  $low
     */
    public function businessRealityRisk(array $low): string
    {
        $explicit = strtoupper(trim((string) ($low['business_reality_risk'] ?? 'LOW')));
        if (in_array($explicit, ['MODERATE', 'HIGH'], true)) {
            return $explicit;
        }

        if ($this->boolValue($low, 'business_premises_implied')
            || $this->boolValue($low, 'recognizable_location')
            || $this->boolValue($low, 'skyline_or_landmark')
            || $this->boolValue($low, 'signage_or_branding')
            || $this->boolValue($low, 'fake_staff_or_customers')
            || $this->boolValue($low, 'unverified_exact_product')) {
            return 'HIGH';
        }

        return 'LOW';
    }

    /**
     * @param  array<string, mixed>  $low
     */
    public function topicRelevance(array $low): string
    {
        $explicit = strtoupper(trim((string) ($low['topic_relevance'] ?? 'STRONG')));
        if (in_array($explicit, ['STRONG', 'MODERATE', 'WEAK', 'NONE'], true)) {
            return $explicit;
        }

        if (($low['topic_relevance'] ?? null) === false) {
            return 'NONE';
        }

        return 'STRONG';
    }

    /**
     * @param  array<string, mixed>  $low
     */
    private function lowTopicRelevance(array $low): bool
    {
        $value = $low['topic_relevance'] ?? null;
        if ($value === false || $value === 'false') {
            return true;
        }
        if (is_string($value)) {
            return in_array(strtoupper(trim($value)), ['NONE', 'WEAK'], true);
        }

        if (array_key_exists('topic_relevance_score', $low)) {
            return (float) $low['topic_relevance_score'] < 0.6;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $low
     */
    private function boolValue(array $low, string $key): bool
    {
        $value = $low[$key] ?? false;
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', '1', 'yes'], true);
        }
        if (is_int($value) || is_float($value)) {
            return $value === 1 || $value === 1.0;
        }

        return false;
    }
}
