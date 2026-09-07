<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20M — deterministic CATEGORY_CONTEXT normalizer.
 *
 * Converts the canonical GBP/business primary category (bar, restaurant,
 * Lounge bar, dental_clinic, ...) into ONE broad visual category phrase.
 * CATEGORY_CONTEXT is deliberately NOT a scene: it says only which broad
 * visual/category world the photograph belongs to ("restaurant hospitality",
 * "hospitality / nightlife", "dental wellness / oral care"), never "inside a
 * restaurant" or "at a rooftop".
 */
final class GreplioPostCategoryContextService
{
    public const PROMPT_VERSION = 'STEP20M_CATEGORY_CONTEXT_V1';

    public function normalize(string $category): string
    {
        $normalized = mb_strtolower(trim($category));
        $spaced = trim((string) preg_replace('/[\s_\-]+/', ' ', $normalized));
        if ($spaced === '') {
            return '';
        }

        $exact = [
            'bar' => 'hospitality / nightlife',
            'lounge bar' => 'lounge / hospitality',
            'restaurant' => 'restaurant hospitality',
            'dental clinic' => 'dental wellness / oral care',
        ];
        if (isset($exact[$spaced])) {
            return $exact[$spaced];
        }

        if (str_contains($spaced, 'dental') || str_contains($spaced, 'oral')) {
            return 'dental wellness / oral care';
        }
        if (str_contains($spaced, 'lounge')) {
            return 'lounge / hospitality';
        }
        if (str_contains($spaced, 'restaurant') || str_contains($spaced, 'bistro')) {
            return 'restaurant hospitality';
        }
        if (str_contains($spaced, 'bar')) {
            return 'hospitality / nightlife';
        }
        if (str_contains($spaced, 'hotel')) {
            return 'hotel hospitality';
        }
        if (str_contains($spaced, 'real estate')) {
            return 'real-estate lifestyle';
        }

        return 'hospitality';
    }
}
