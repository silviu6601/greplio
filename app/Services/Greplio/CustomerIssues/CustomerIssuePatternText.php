<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;

/**
 * Step 26B — customer-facing pattern wording.
 *
 * Counts come from the deterministic row stored on the analysis (database
 * facts, never the model). This service only decides whether a pattern is
 * meaningful enough to show and how to phrase it in plain business language:
 * a manager never sees "0 vs 0" or an empty trend line.
 */
class CustomerIssuePatternText
{
    /**
     * @param  array<string, mixed>  $recurrence
     */
    public function forRecurrence(array $recurrence, string $code, bool $sensitive = false): ?string
    {
        if (! CustomerIssueCode::isKnown($code) || $code === CustomerIssueCode::NO_SPECIFIC_ISSUE) {
            return null;
        }

        $last30 = (int) ($recurrence['last_30_days'] ?? 0);
        $previous30 = (int) ($recurrence['previous_30_days'] ?? 0);
        $last90 = (int) ($recurrence['last_90_days'] ?? 0);

        if (! $this->isMeaningful($last30, $previous30, $last90, $sensitive)) {
            return null;
        }

        $noun = CustomerIssueCode::recurrenceNoun($code, max(1, $last30 > 0 ? $last30 : $last90));

        if ($last30 >= 2) {
            if ($previous30 === 0) {
                return __(':count :noun in the last 30 days; none in the previous 30 days.', [
                    'count' => $last30,
                    'noun' => $noun,
                ]);
            }

            if ($last30 !== $previous30) {
                return $last30 > $previous30
                    ? __(':count :noun in the last 30 days, up from :previous in the previous 30 days.', [
                        'count' => $last30,
                        'noun' => $noun,
                        'previous' => $previous30,
                    ])
                    : __(':count :noun in the last 30 days, down from :previous in the previous 30 days.', [
                        'count' => $last30,
                        'noun' => $noun,
                        'previous' => $previous30,
                    ]);
            }

            return __(':count :noun in the last 30 days, the same as the previous 30 days.', [
                'count' => $last30,
                'noun' => $noun,
            ]);
        }

        if ($last30 === 1) {
            return __('First :noun in the last 30 days.', ['noun' => $noun]);
        }

        return __(':count :noun in the last 90 days; none in the last 30 days.', [
            'count' => $last90,
            'noun' => CustomerIssueCode::recurrenceNoun($code, max(1, $last90)),
        ]);
    }

    private function isMeaningful(int $last30, int $previous30, int $last90, bool $sensitive): bool
    {
        if ($last30 >= 2) {
            return true;
        }

        if ($sensitive && $last30 >= 1) {
            return true;
        }

        if ($last30 === 1 && $previous30 === 0) {
            return true;
        }

        return $last30 === 0 && $last90 >= 3;
    }
}
