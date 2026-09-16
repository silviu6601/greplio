<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Models\Review;
use Illuminate\Support\Carbon;

/**
 * Step 26A — recurring issue intelligence.
 *
 * DeepSeek classifies the issue; DATABASE FACTS count recurrence. The model is
 * never asked for a count and never supplies one: this service reads the
 * normalized shadow store and produces the only numbers Greplio may show.
 */
class CustomerIssueRecurrenceService
{
    public function __construct(
        private readonly CustomerIssueAnalysisStore $store,
    ) {}

    /**
     * Stable corpus timestamp for a review (see CustomerIssueAnalysisStore).
     */
    public function reviewDate(Review $review): Carbon
    {
        return $this->store->reviewDate($review);
    }

    /**
     * Deterministic recurrence facts for one issue at one location.
     *
     * The window is anchored on the REVIEW's own date, so counts are a
     * property of the corpus and never of the order in which reviews were
     * analyzed.
     *
     * @return array{
     *     primary_issue_code: string,
     *     anchor: string,
     *     last_30_days: int,
     *     previous_30_days: int,
     *     last_90_days: int,
     *     trend: string,
     *     insight: string|null,
     *     history: array<string, int>
     * }
     */
    public function facts(Review $review, string $primaryIssueCode, ?Carbon $asOf = null): array
    {
        $anchor = ($asOf ?? $this->store->reviewDate($review))->copy();
        $locationId = (int) $review->location_id;

        $occurrences = $this->store->occurrences($locationId, $primaryIssueCode, $anchor, (int) $review->id);
        $history = $this->store->issueCountsForLocation($locationId, $anchor, 90, (int) $review->id);

        $last30 = $occurrences['last_30_days'];
        $previous30 = $occurrences['previous_30_days'];

        $trend = match (true) {
            $last30 > $previous30 => 'rising',
            $last30 < $previous30 => 'falling',
            default => 'flat',
        };

        $noun = CustomerIssueCode::recurrenceNoun($primaryIssueCode, max(1, $occurrences['last_90_days']));

        $insight = match (true) {
            $last30 === 0 && $occurrences['last_90_days'] === 0 => null,
            $last30 === 0 => __(':count :noun in the last 90 days.', [
                'count' => $occurrences['last_90_days'],
                'noun' => CustomerIssueCode::recurrenceNoun($primaryIssueCode, max(1, $occurrences['last_90_days'])),
            ]),
            $last30 > $previous30 => __(':count :noun in the last 30 days, up from :previous in the previous 30 days.', [
                'count' => $last30,
                'noun' => CustomerIssueCode::recurrenceNoun($primaryIssueCode, max(1, $last30)),
                'previous' => $previous30,
            ]),
            $last30 < $previous30 => __(':count :noun in the last 30 days, down from :previous in the previous 30 days.', [
                'count' => $last30,
                'noun' => CustomerIssueCode::recurrenceNoun($primaryIssueCode, max(1, $last30)),
                'previous' => $previous30,
            ]),
            default => __(':count :noun in the last 30 days, the same as the previous 30 days.', [
                'count' => $last30,
                'noun' => CustomerIssueCode::recurrenceNoun($primaryIssueCode, max(1, $last30)),
            ]),
        };

        return [
            'primary_issue_code' => $primaryIssueCode,
            'anchor' => $occurrences['anchor'],
            'last_30_days' => $last30,
            'previous_30_days' => $previous30,
            'last_90_days' => $occurrences['last_90_days'],
            'trend' => $trend,
            'insight' => $insight,
            'history' => $history,
        ];
    }

    /**
     * Bounded, already-counted history handed to the engine as verified
     * context. Counts come from the database, never from the model.
     *
     * @return array<string, mixed>
     */
    public function contextForLocation(Review $review, int $days = 90): array
    {
        $anchor = $this->store->reviewDate($review);
        $history = $this->store->issueCountsForLocation((int) $review->location_id, $anchor, $days, (int) $review->id);

        $lines = [];
        foreach ($history as $code => $count) {
            if ($count < 1) {
                continue;
            }

            $lines[] = __(':count × :issue', [
                'count' => $count,
                'issue' => CustomerIssueCode::labels()[$code] ?? $code,
            ]);
        }

        return [
            'window_days' => $days,
            'window_ends_at' => $anchor->toDateString(),
            'counts_by_issue' => $history,
            'summary' => $lines === [] ? null : implode(', ', $lines),
            'source' => 'greplio_persisted_issue_history',
        ];
    }

    /**
     * Corpus-level recurrence for one location (order independent), used by the
     * Step 26A.1 benchmark and the forensic archive.
     *
     * @return array{as_of: string, window_days: int, counts: array<string, array<string, mixed>>, insights: array<string, string>}
     */
    public function corpusSummary(int $locationId, ?Carbon $asOf = null, int $windowDays = 90): array
    {
        $windows = $this->store->corpusWindows($locationId, ($asOf ?? now())->copy(), $windowDays);

        $insights = [];
        foreach ($windows['counts'] as $code => $window) {
            $noun = CustomerIssueCode::recurrenceNoun($code, max(1, (int) $window['last_30_days']));

            $insights[$code] = match (true) {
                (int) $window['last_30_days'] === 0 && (int) $window['last_90_days'] === 0 => __('No occurrences in the last 90 days.'),
                (int) $window['last_30_days'] === 0 => __(':count :noun in the last 90 days.', [
                    'count' => $window['last_90_days'],
                    'noun' => CustomerIssueCode::recurrenceNoun($code, max(1, (int) $window['last_90_days'])),
                ]),
                (int) $window['delta'] > 0 => __(':count :noun in the last 30 days, up from :previous in the previous 30 days.', [
                    'count' => $window['last_30_days'],
                    'noun' => $noun,
                    'previous' => $window['previous_30_days'],
                ]),
                (int) $window['delta'] < 0 => __(':count :noun in the last 30 days, down from :previous in the previous 30 days.', [
                    'count' => $window['last_30_days'],
                    'noun' => $noun,
                    'previous' => $window['previous_30_days'],
                ]),
                default => __(':count :noun in the last 30 days, the same as the previous 30 days.', [
                    'count' => $window['last_30_days'],
                    'noun' => $noun,
                ]),
            };
        }

        return $windows + ['insights' => $insights];
    }
}
