<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C — deterministic review-growth opportunity gate.
 *
 * The gate only answers one question: may a customer action even be
 * *considered*? It is intentionally conservative and evidence-based:
 *
 * - a rating difference alone is not enough;
 * - a lower review count alone is not enough;
 * - Local Visibility weakness/rank movement alone is never a reason;
 * - an open campaign or a recent send means monitor instead of preparing more.
 *
 * Thresholds are safety/evidence gates, not the business decision: DeepSeek
 * reasons inside this evidence and may still return MONITOR.
 */
class ReviewGrowthOpportunityGate
{
    public const OUTCOME_CONSIDER = 'CONSIDER_ACTION';

    /**
     * Evidence is sufficient, but workflow state (an open campaign or a recent
     * send) must produce MONITOR. The model still reasons about the real
     * evidence so the decision is explainable, and the validator enforces the
     * monitor outcome deterministically.
     */
    public const OUTCOME_MONITOR_BLOCKED = 'MONITOR_WORKFLOW_BLOCKED';

    public const OUTCOME_MONITOR = 'MONITOR';

    public const OUTCOME_NEED_CUSTOMERS = 'NEED_CUSTOMERS';

    public const OUTCOME_GATHER_MORE_DATA = 'GATHER_MORE_DATA';

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $sufficiency
     * @return array{outcome: string, signals: array<int, string>, blockers: array<int, string>, reason: string}
     */
    public function evaluate(array $packet, array $sufficiency): array
    {
        if (! (bool) ($sufficiency['action_considerable'] ?? false)) {
            return [
                'outcome' => $sufficiency['state'] === ReviewGrowthDataSufficiency::NO_ELIGIBLE_CUSTOMERS
                    ? self::OUTCOME_NEED_CUSTOMERS
                    : self::OUTCOME_GATHER_MORE_DATA,
                'signals' => [],
                'blockers' => (array) ($sufficiency['reasons'] ?? []),
                'reason' => (string) ($sufficiency['state'] ?? 'insufficient_data'),
            ];
        }

        $gate = (array) config('services.greplio.review_growth.manager', []);
        $profile = (array) $packet['profile'];
        $reviews = (array) $packet['reviews'];
        $campaign = (array) $packet['campaign'];
        $gaps = (array) $packet['gaps'];

        $signals = [];
        $blockers = [];

        /* Never prepare more work while a campaign is already waiting for a human. */
        if ($campaign['open_campaign_id'] !== null) {
            $blockers[] = (bool) $campaign['open_campaign_approved']
                ? 'campaign_approved_and_waiting'
                : 'campaign_already_waiting_for_review';
        }

        $cooldownDays = (int) $reviews['cooldown_window_days'];
        if ($campaign['days_since_last_send'] !== null && (int) $campaign['days_since_last_send'] < $cooldownDays) {
            $blockers[] = 'campaign_sent_within_cooldown_window';
        }

        if ($blockers !== []) {
            return [
                'outcome' => self::OUTCOME_MONITOR_BLOCKED,
                'signals' => [],
                'blockers' => $blockers,
                'reason' => 'workflow_state_blocks_new_work',
            ];
        }

        $minRatingGap = (float) ($gate['min_rating_gap'] ?? 0.3);
        $maxReviewRatio = (float) ($gate['max_review_ratio_vs_competitor_median'] ?? 0.6);
        $maxVelocityRatio = (float) ($gate['max_velocity_ratio_vs_previous'] ?? 0.5);
        $droughtDays = (int) ($gate['review_drought_days'] ?? 45);
        $healthyReviews = (int) ($gate['healthy_reviews_last_30d'] ?? 5);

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
         * A healthy, strong location is explicitly a MONITOR outcome — this is
         * the anti-"fake AI productivity" rule.
         */
        $strongRating = $profile['rating'] !== null && (float) $profile['rating'] >= 4.5;
        $healthyFlow = (int) $reviews['reviews_last_30d'] >= $healthyReviews;
        $noGap = $signals === [];

        if ($noGap && ($strongRating || $healthyFlow)) {
            return [
                'outcome' => self::OUTCOME_MONITOR,
                'signals' => [],
                'blockers' => [],
                'reason' => $strongRating && $healthyFlow ? 'strong_rating_and_healthy_flow' : 'healthy_review_flow',
            ];
        }

        if ($noGap) {
            return [
                'outcome' => self::OUTCOME_MONITOR,
                'signals' => [],
                'blockers' => [],
                'reason' => 'no_review_growth_gap_supported_by_evidence',
            ];
        }

        return [
            'outcome' => self::OUTCOME_CONSIDER,
            'signals' => $signals,
            'blockers' => [],
            'reason' => 'evidence_supports_considering_a_review_request',
        ];
    }
}
