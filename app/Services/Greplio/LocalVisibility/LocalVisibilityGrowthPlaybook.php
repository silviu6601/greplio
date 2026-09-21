<?php

namespace App\Services\Greplio\LocalVisibility;

/**
 * Step 31C — versioned Local Growth playbook.
 *
 * Google Business Profile local ranking guidance is the primary authority:
 * local results are driven by relevance, distance and prominence, and the
 * exact weighting is not published. Every other consideration below is a
 * measurement/analysis pattern, never a claimed ranking truth.
 */
class LocalVisibilityGrowthPlaybook
{
    public const VERSION = 'local-growth-playbook:v1';

    /**
     * @return array<string, mixed>
     */
    public function guidance(): array
    {
        return [
            'authority' => [
                'primary' => 'Google Business Profile local ranking guidance',
                'known_signals' => ['relevance', 'distance', 'prominence'],
                'unknown' => 'The exact weighting of local ranking signals is not published.',
            ],
            'allowed_claims' => [
                'this is a supported relevance opportunity',
                'this competitor repeatedly appears in the same sampled searches',
                'the action may strengthen information relevant to that search',
                'Greplio will re-measure after the action',
                'visibility changed after the action (never "the action caused it")',
            ],
            'forbidden_claims' => [
                'any statement that an action caused or will cause a ranking change',
                'any statement that reviews are why a competitor ranks higher',
                'any promise, guarantee or timeline for ranking movement',
                'any invented service, business fact, competitor motive or algorithm detail',
            ],
            'decision_order' => [
                '1. Is there a real measured visibility problem?',
                '2. Does the business need to do anything now?',
                '3. What is the single best supported action?',
                '4. Can Greplio prepare or do it?',
                '5. When will Greplio check whether it helped?',
            ],
            'measurement_maintenance' => 'Refreshing measurements, repairing tracked searches, adding missing area measurements, waiting for more data and monitoring the next cycle are Greplio work, never customer tasks.',
            'preferred_actions' => [
                'prefer doing work for the customer over assigning them another task',
                'prefer no action over an unsupported action',
                'one customer-facing action per location, maximum',
            ],
            /*
             * Step 31C.2 — the deterministic relevance gate. An action becomes
             * customer-primary only when the playbook can defend the connection
             * between the measured problem, the verified condition and the
             * intervention.
             */
            'relevance_gate' => [
                'discoverability_issue_keys' => [
                    'missing_primary_category',
                    'missing_additional_category',
                    'missing_categories',
                    'missing_phone',
                    'missing_website',
                    'missing_hours',
                    'missing_special_hours',
                    'missing_description',
                    'missing_logo',
                    'missing_photos',
                    'missing_attributes',
                    'unclaimed_profile',
                    'incorrect_primary_category',
                    'incorrect_phone',
                    'incorrect_website',
                    'incorrect_hours',
                ],
                /*
                 * A Google Post (or a prepared post draft) is content work, not
                 * a remedy for a measured search weakness: presenting it as the
                 * Local Visibility action would imply an SEO effect Greplio
                 * cannot support.
                 */
                'non_visibility_remedy_issue_keys' => [
                    'publish_google_post',
                ],
                'content_family_requires_supported_reason' => true,
                'review_growth' => [
                    'min_competitor_occurrences' => 4,
                    'min_rating_gap' => 0.3,
                    'max_review_ratio_vs_competitor_median' => 0.75,
                    'basis' => 'Recurring competitors measured in the same sampled searches with a materially stronger rating or review base, compared with the verified profile rating and review count.',
                ],
                'profile_basis' => 'A verified, still-present Profile Health issue that affects how customers find or understand the business.',
                'verification' => 'Every supported action carries a recheck plan over the same eligible searches; Greplio never claims the action caused a ranking change.',
            ],
        ];
    }

    public function hash(): string
    {
        return hash('sha256', (string) json_encode($this->guidance(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
