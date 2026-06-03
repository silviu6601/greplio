<?php

namespace App\Constants;

class BrandVoiceTone
{
    public const PROFESSIONAL = 'professional';

    public const WARM = 'warm';

    public const FRIENDLY = 'friendly';

    public const LUXURY = 'luxury';

    public const LEGAL_SAFE = 'legal-safe';

    public const HEALTHCARE_SAFE = 'healthcare-safe';

    public const HOSPITALITY_STYLE = 'hospitality-style';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::PROFESSIONAL => __('Professional'),
            self::WARM => __('Warm'),
            self::FRIENDLY => __('Friendly'),
            self::LUXURY => __('Luxury'),
            self::LEGAL_SAFE => __('Legal-safe'),
            self::HEALTHCARE_SAFE => __('Healthcare-safe'),
            self::HOSPITALITY_STYLE => __('Hospitality-style'),
        ];
    }
}
