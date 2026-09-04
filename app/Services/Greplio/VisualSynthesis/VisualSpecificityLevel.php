<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D specificity budget.
 *
 * AI image generation may freely use TOPIC_SPECIFIC and CATEGORY_SPECIFIC
 * concepts. BUSINESS_REALITY_SPECIFIC is reserved for an explicit approved
 * reference/media workflow and is never an AI-generation default.
 */
enum VisualSpecificityLevel: string
{
    case TopicSpecific = 'TOPIC_SPECIFIC';
    case CategorySpecific = 'CATEGORY_SPECIFIC';
    case BusinessRealitySpecific = 'BUSINESS_REALITY_SPECIFIC';

    /**
     * @return array<int, string>
     */
    public static function aiAllowedValues(): array
    {
        return [
            self::TopicSpecific->value,
            self::CategorySpecific->value,
        ];
    }

    public function isAiAllowed(): bool
    {
        return $this !== self::BusinessRealitySpecific;
    }
}
