<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C — deterministic verification plan.
 *
 * Only observable review outcomes are compared. Local Visibility rank movement
 * is never the primary success metric and no plan may claim causation.
 */
class ReviewGrowthVerificationPlan
{
    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $aiPlan
     * @return array<string, mixed>
     */
    public function build(array $packet, array $aiPlan = []): array
    {
        $profile = (array) $packet['profile'];
        $reviews = (array) $packet['reviews'];
        $windows = array_values(array_unique(array_map(
            'intval',
            (array) config('services.greplio.review_growth.manager.verification_windows_days', [30, 60, 90]),
        )));
        sort($windows);

        $recheck = (int) ($aiPlan['recheck_after_days'] ?? 0);
        $recheck = $recheck > 0 ? max(14, min(180, $recheck)) : 30;

        return [
            'what_will_be_compared' => __('Whether the verified review count, the verified rating and the number of new reviews change on this location after the campaign, using Google profile data and stored review activity only.'),
            'metrics' => [
                'verified_review_count',
                'verified_rating',
                'new_reviews_in_window',
                'review_velocity_per_day',
            ],
            'windows_days' => $windows,
            'recheck_after_days' => $recheck,
            'baseline' => [
                'rating' => $profile['rating'],
                'total_reviews' => $profile['total_reviews'],
                'reviews_last_30d' => $reviews['reviews_last_30d'],
                'reviews_last_90d' => $reviews['reviews_last_90d'],
                'velocity_per_day_90d' => $reviews['velocity_per_day_90d'],
                'captured_at' => now()->toIso8601String(),
            ],
            'not_a_success_metric' => 'local_search_ranking_position',
            'causation_claimed' => false,
            'causation_statement' => __('Greplio compares what changed. It never claims the review request caused a ranking change.'),
            'authoritative_sources' => [
                'owner_rating_and_review_count:business_profile_snapshot.latest',
                'review_activity:stored_review_rows',
            ],
            'limitations' => array_values((array) ($packet['freshness']['limitations'] ?? [])),
        ];
    }
}
