<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C — deterministic data-sufficiency states.
 *
 * Greplio never forces a recommendation out of thin evidence: each state has a
 * fixed reason and a customer-safe explanation.
 */
class ReviewGrowthDataSufficiency
{
    public const ENOUGH_DATA = 'ENOUGH_DATA';

    public const INSUFFICIENT_PROFILE = 'INSUFFICIENT_PROFILE';

    public const INSUFFICIENT_REVIEW_HISTORY = 'INSUFFICIENT_REVIEW_HISTORY';

    public const INSUFFICIENT_COMPETITOR_DATA = 'INSUFFICIENT_COMPETITOR_DATA';

    public const NO_ELIGIBLE_CUSTOMERS = 'NO_ELIGIBLE_CUSTOMERS';

    public const STALE_DATA = 'STALE_DATA';

    /**
     * @param  array<string, mixed>  $packet
     * @return array{state: string, reasons: array<int, string>, customer_message: string|null, action_considerable: bool}
     */
    public function evaluate(array $packet): array
    {
        $profile = (array) $packet['profile'];
        $reviews = (array) $packet['reviews'];
        $competitors = (array) $packet['competitors'];
        $audience = (array) $packet['audience'];
        $freshness = (array) $packet['freshness'];

        $minHistoryRows = (int) config('services.greplio.review_growth.manager.min_review_history_rows', 2);
        $minHistoryDays = (int) config('services.greplio.review_growth.manager.min_review_history_days', 21);

        if ($profile['rating'] === null || $profile['total_reviews'] === null) {
            return $this->result(
                self::INSUFFICIENT_PROFILE,
                ['verified_profile_metric_missing'],
                __('Greplio needs the verified Google rating and review count before it can judge review growth.'),
            );
        }

        if ((bool) $freshness['profile_stale']) {
            return $this->result(
                self::STALE_DATA,
                ['profile_snapshot_stale'],
                __('Greplio will judge this location after the next Google profile refresh.'),
            );
        }

        if ((int) $reviews['history_rows'] < $minHistoryRows
            || (int) ($reviews['history_span_days'] ?? 0) < $minHistoryDays) {
            return $this->result(
                self::INSUFFICIENT_REVIEW_HISTORY,
                ['review_history_too_thin'],
                __('Greplio is still collecting this location’s review history before judging growth.'),
            );
        }

        if ((int) $competitors['recurring_count'] === 0) {
            return $this->result(
                self::INSUFFICIENT_COMPETITOR_DATA,
                ['no_recurring_competitor_evidence'],
                __('Greplio has not observed recurring local competitors for this location yet.'),
            );
        }

        if ((int) $audience['eligible_email'] === 0 && (int) $audience['eligible_sms'] === 0) {
            return $this->result(
                self::NO_ELIGIBLE_CUSTOMERS,
                ['no_consented_eligible_customers'],
                __('Greplio needs customers who gave permission before it can prepare a review request.'),
            );
        }

        return $this->result(self::ENOUGH_DATA, [], null);
    }

    /**
     * @param  array<int, string>  $reasons
     * @return array{state: string, reasons: array<int, string>, customer_message: string|null, action_considerable: bool}
     */
    private function result(string $state, array $reasons, ?string $customerMessage): array
    {
        return [
            'state' => $state,
            'reasons' => $reasons,
            'customer_message' => $customerMessage,
            'action_considerable' => $state === self::ENOUGH_DATA,
        ];
    }
}
