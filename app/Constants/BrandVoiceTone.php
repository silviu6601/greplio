<?php

namespace App\Constants;

class BrandVoiceTone
{
    public const PROFESSIONAL = 'professional';

    public const CALM_WARM_CASUAL_PROFESSIONAL = 'calm-warm-casual-professional';

    public const WARM = 'warm';

    public const FRIENDLY = 'friendly';

    public const CALM = 'calm';

    public const PREMIUM = 'premium';

    public const CASUAL = 'casual';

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
            self::CALM_WARM_CASUAL_PROFESSIONAL => __('Calm, warm, casual, professional'),
            self::PROFESSIONAL => __('Professional'),
            self::FRIENDLY => __('Friendly'),
            self::WARM => __('Warm'),
            self::CALM => __('Calm'),
            self::PREMIUM => __('Premium'),
            self::CASUAL => __('Casual'),
            self::LUXURY => __('Luxury'),
            self::LEGAL_SAFE => __('Legal-safe'),
            self::HEALTHCARE_SAFE => __('Healthcare-safe'),
            self::HOSPITALITY_STYLE => __('Hospitality-style'),
        ];
    }

    public static function normalize(?string $tone): string
    {
        $tone = trim((string) $tone);

        if (array_key_exists($tone, self::options())) {
            return $tone;
        }

        $lower = str($tone)->lower();

        return match (true) {
            $lower->contains('calm') && $lower->contains('warm') && $lower->contains('casual') && $lower->contains('professional') => self::CALM_WARM_CASUAL_PROFESSIONAL,
            $lower->contains('premium') || $lower->contains('luxury') => self::PREMIUM,
            $lower->contains('friendly') => self::FRIENDLY,
            $lower->contains('warm') || $lower->contains('hospitality') => self::WARM,
            $lower->contains('calm') => self::CALM,
            $lower->contains('casual') => self::CASUAL,
            default => self::PROFESSIONAL,
        };
    }
}
