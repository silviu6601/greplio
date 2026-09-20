<?php

namespace App\Services\Greplio\LocalVisibility;

/**
 * Step 31A — the small, versioned local-visibility playbook.
 *
 * Highest authority is Google's own Google Business Profile local-ranking
 * guidance: relevance, distance and prominence. Greplio does not pretend
 * Google publishes exact weights, and methodology notes below are about how
 * Greplio *measures* (sampled Google Maps observations), not about how Google
 * ranks.
 */
class LocalVisibilityPlaybook
{
    public const VERSION = 'local-visibility-playbook:v1';

    /**
     * @return array<string, mixed>
     */
    public function guidance(): array
    {
        return [
            'version' => self::VERSION,
            'authority' => 'Google Business Profile local ranking guidance (relevance, distance, prominence).',
            'factors' => [
                [
                    'key' => 'relevance',
                    'what_google_says' => 'How well a business matches what someone searched for.',
                    'what_greplio_can_see' => 'Which tracked searches the business appears in, and for which it does not appear at all.',
                ],
                [
                    'key' => 'distance',
                    'what_google_says' => 'How far the business is from the place the searcher is looking in.',
                    'what_greplio_can_see' => 'That the same search measured from near the business and from a broader area can return different result sets.',
                ],
                [
                    'key' => 'prominence',
                    'what_google_says' => 'How well known a business is, including reviews, ratings and other information about it.',
                    'what_greplio_can_see' => 'Review count, rating and how often the same competitors appear in the sampled result sets.',
                ],
                [
                    'key' => 'profile_completeness',
                    'what_google_says' => 'Accurate, complete business information helps Google understand the business.',
                    'what_greplio_can_see' => 'Verified profile fields and open profile-health issues from the connected profile data.',
                ],
            ],
            'measurement_method' => [
                'Greplio samples Google Maps local results for a small set of grounded tracked searches.',
                'Each observation is recorded with the exact search, the origin it was measured from, and the observed position.',
                'Not appearing in the sampled result window is recorded as not found: Greplio never estimates a position.',
                'Two origins exist today: near your business (its own coordinates) and across your area (a wider market reference).',
                'Observations are samples, not a full ranking census, so small differences can be noise.',
            ],
            'forbidden_claims' => [
                'Any claim about why Google ranks a business at a position.',
                'Any promise that an action will improve rankings.',
                'Any estimated or invented position that was not observed.',
            ],
            'prefer' => 'One practical next step tied to an existing Greplio workflow over a long SEO checklist.',
        ];
    }

    public function hash(): string
    {
        return hash('sha256', json_encode($this->guidance(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }
}
