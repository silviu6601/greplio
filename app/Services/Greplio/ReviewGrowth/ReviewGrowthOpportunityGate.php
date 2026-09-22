<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C.1 — deterministic REPUTATION opportunity gate.
 *
 * This gate answers one question only: may Greplio even consider asking genuine
 * customers for reviews, based on verified reputation evidence?
 *
 * It deliberately never receives:
 * - eligible customer counts
 * - existing campaign / approval state
 * - sender (SMTP/Twilio) configuration
 *
 * Those are execution facts and are evaluated separately, after the opportunity
 * decision (see ReviewGrowthExecutionReadiness).
 *
 * Evidence boundaries:
 * - a rating difference alone is not enough;
 * - a smaller review base alone is not enough;
 * - observed search visibility is never a reason on its own.
 */
class ReviewGrowthOpportunityGate
{
    /** Evidence supports considering an honest-feedback request. */
    public const OUTCOME_CONSIDER = 'CONSIDER_ACTION';

    /** Evidence is sufficient, but does not support asking customers anything. */
    public const OUTCOME_MONITOR = 'MONITOR';

    /** Reputation evidence itself is too thin or too stale to judge. */
    public const OUTCOME_GATHER_MORE_DATA = 'GATHER_MORE_DATA';

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @return array{outcome: string, signals: array<int, string>, blockers: array<int, string>, reason: string, inputs: array<int, string>}
     */
    public function evaluate(array $packet, array $sufficiency): array
    {
        if (! (bool) ($sufficiency['action_considerable'] ?? false)) {
            return [
                'outcome' => self::OUTCOME_GATHER_MORE_DATA,
                'signals' => [],
                'blockers' => (array) ($sufficiency['reasons'] ?? []),
                'reason' => (string) ($sufficiency['state'] ?? 'insufficient_data'),
                'inputs' => $this->inputs(),
            ];
        }

        $thresholds = (array) config('services.greplio.review_growth.manager', []);
        $profile = (array) $packet['profile'];
        $reviews = (array) $packet['reviews'];
        $gaps = (array) $packet['gaps'];

        $signals = [];

        $minRatingGap = (float) ($thresholds['min_rating_gap'] ?? 0.3);
        $maxReviewRatio = (float) ($thresholds['max_review_ratio_vs_competitor_median'] ?? 0.6);
        $maxVelocityRatio = (float) ($thresholds['max_velocity_ratio_vs_previous'] ?? 0.5);
        $droughtDays = (int) ($thresholds['review_drought_days'] ?? 45);
        $healthyReviews = (int) ($thresholds['healthy_reviews_last_30d'] ?? 5);

        if ($gaps['rating_gap'] !== null && (float) $gaps['rating_gap'] >= $minRatingGap) {
            $signals[] = 'materially_weaker_rating_than_recurring_competitors';
        }

        if ($gaps['review_count_ratio_vs_competitor_median'] !== null
            && (float) $gaps['review_count_ratio_vs_competitor_median'] <= $maxReviewRatio) {
            $signals[] = 'materially_smaller_review_base_than_recurring_competitors';
        }

        $previousVelocity = (float) $reviews['velocity_per_day_previous_90d'];
        $recentVelocity = (float) $reviews['velocity_per_day_90d'];

        if ($previousVelocity > 0
            && $recentVelocity <= $previousVelocity * $maxVelocityRatio
            && (int) $reviews['reviews_last_90d'] < (int) $reviews['previous_90d']) {
            $signals[] = 'review_velocity_deterioration';
        }

        if ((int) $reviews['reviews_last_30d'] === 0
            && $reviews['days_since_latest_review'] !== null
            && (int) $reviews['days_since_latest_review'] >= $droughtDays) {
            $signals[] = 'review_drought_for_previously_active_location';
        }

        /*
         * Healthy momentum is explicitly MONITOR: a strong rating and/or a
         * healthy review flow never justifies asking customers for reviews.
         */
        $strongRating = $profile['rating'] !== null && (float) $profile['rating'] >= 4.5;
        $healthyFlow = (int) $reviews['reviews_last_30d'] >= $healthyReviews;

        if ($signals === []) {
            return [
                'outcome' => self::OUTCOME_MONITOR,
                'signals' => [],
                'blockers' => [],
                'reason' => $strongRating && $healthyFlow
                    ? 'strong_rating_and_healthy_flow'
                    : 'no_review_growth_gap_supported_by_evidence',
                'inputs' => $this->inputs(),
            ];
        }

        /*
         * A single weak signal is not a decision by itself: with a strong
         * rating AND healthy recent flow the evidence is judged healthy even
         * when one competitor gap exists. Otherwise the model reasons inside
         * these evidence boundaries.
         */
        if ($strongRating && $healthyFlow) {
            return [
                'outcome' => self::OUTCOME_MONITOR,
                'signals' => $signals,
                'blockers' => [],
                'reason' => 'strong_rating_and_healthy_flow_outweighs_weak_signal',
                'inputs' => $this->inputs(),
            ];
        }

        return [
            'outcome' => self::OUTCOME_CONSIDER,
            'signals' => $signals,
            'blockers' => [],
            'reason' => 'evidence_supports_considering_an_honest_feedback_request',
            'inputs' => $this->inputs(),
        ];
    }

    /**
     * The evidence classes this gate is allowed to read. The safety audit uses
     * this list to prove execution facts never influenced the decision.
     *
     * @return array<int, string>
     */
    public function inputs(): array
    {
        return [
            'profile.rating',
            'profile.total_reviews',
            'reviews.reviews_last_30d',
            'reviews.reviews_last_90d',
            'reviews.previous_30d',
            'reviews.previous_90d',
            'reviews.velocity_per_day_90d',
            'reviews.velocity_per_day_previous_90d',
            'reviews.days_since_latest_review',
            'competitors.recurring_count',
            'competitors.competitor_rating_best',
            'competitors.competitor_review_median',
            'gaps.rating_gap',
            'gaps.review_count_ratio_vs_competitor_median',
        ];
    }
}
