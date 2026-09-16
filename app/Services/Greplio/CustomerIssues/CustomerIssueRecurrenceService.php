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
     * Deterministic recurrence facts for one issue at one location.
     *
     * @return array{
     *     primary_issue_code: string,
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
        $asOf = ($asOf ?? now())->copy();
        $locationId = (int) $review->location_id;

        $occurrences = $this->store->occurrences($locationId, $primaryIssueCode, $asOf, (int) $review->id);
        $history = $this->store->issueCountsForLocation($locationId, 90, (int) $review->id);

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
        $history = $this->store->issueCountsForLocation((int) $review->location_id, $days, (int) $review->id);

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
            'counts_by_issue' => $history,
            'summary' => $lines === [] ? null : implode(', ', $lines),
            'source' => 'greplio_persisted_issue_history',
        ];
    }
}
