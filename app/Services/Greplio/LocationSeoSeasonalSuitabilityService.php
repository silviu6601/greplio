<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoSuggestion;

class LocationSeoSeasonalSuitabilityService
{
    public const SUITABLE = 'suitable';

    public const VERIFY_FIRST = 'verify_first';

    public const NOT_SUITABLE = 'not_suitable';

    private const BAR_PUB_INCOMPATIBLE = ['bar', 'pub', 'lounge', 'rooftop', 'nightclub', 'nightlife', 'alcohol', 'wine bar', 'cocktail bar'];

    private const SCHOOL_ONLY_TOPICS = ['back to school', 'back-to-school', 'school year'];

    public function evaluate(LocationSeoSuggestion $suggestion): array
    {
        $businessType = $suggestion->metadata['brand_voice_business_type'] ?? $suggestion->metadata['business_type'] ?? $suggestion->tenant?->industryOnboardingSetting?->industry ?? '';
        $title = strtolower($suggestion->title ?? '');

        foreach (self::SCHOOL_ONLY_TOPICS as $topic) {
            if (str_contains($title, $topic)) {
                $incompatible = $this->isIncompatible($businessType);

                if ($incompatible) {
                    return [
                        'status' => self::NOT_SUITABLE,
                        'reason' => "Not suitable for a {$businessType} — back-to-school content fits schools, family services, or kid-focused businesses, not this type of venue.",
                        'should_generate_copy' => false,
                        'allowed_queue' => 'hidden',
                    ];
                }

                return [
                    'status' => self::VERIFY_FIRST,
                    'reason' => 'Back-to-school timing may be relevant, but verify this fits your specific business before using it.',
                    'should_generate_copy' => true,
                    'allowed_queue' => 'verify_first',
                ];
            }
        }

        return [
            'status' => self::SUITABLE,
            'reason' => 'This seasonal topic is generally compatible with your business type.',
            'should_generate_copy' => true,
            'allowed_queue' => 'suggested',
        ];
    }

    private function isIncompatible(string $businessType): bool
    {
        $lower = strtolower(str_replace('_', ' ', $businessType));

        foreach (self::BAR_PUB_INCOMPATIBLE as $keyword) {
            if (str_contains($lower, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
