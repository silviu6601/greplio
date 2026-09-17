<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Models\CustomerIssueAnalysis;
use App\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 26A/26A.1 — durable, normalized shadow results.
 *
 * Recurrence is calculated from THIS table (never from model memory or raw
 * text), so every count Greplio shows a customer is a database fact.
 *
 * Step 26A.1 made the windows deterministic: each row carries the REVIEW date
 * (review_occurred_at) and every count is a window over that column. The same
 * corpus therefore produces identical counts no matter which review was
 * analyzed first.
 */
class CustomerIssueAnalysisStore
{
    /**
     * @param  array<string, mixed>  $recurrence
     */
    public function persist(
        Review $review,
        CustomerIssueIntelligenceResult $result,
        array $recurrence,
        string $promptVersion,
    ): CustomerIssueAnalysis {
        $meta = $result->meta;

        return CustomerIssueAnalysis::query()->updateOrCreate(
            [
                'tenant_id' => $review->tenant_id,
                'review_id' => $review->id,
                'prompt_version' => $promptVersion,
            ],
            [
                'location_id' => $review->location_id,
                'playbook_version' => $meta['playbook_version'] ?? null,
                'provider' => $meta['provider'] ?? null,
                'model' => $meta['model'] ?? null,
                'needs_business_action' => $result->needsBusinessAction,
                'priority' => $result->priority,
                'primary_issue' => $result->primaryIssue,
                'primary_issue_code' => $result->primaryIssueCode,
                'issue_codes' => $result->issueCodes,
                'what_happened' => $result->whatHappened,
                'recommended_next_step' => $result->recommendedNextStep,
                'reply_timing' => $result->replyTiming,
                'customer_recovery_goal' => $result->customerRecoveryGoal,
                'things_to_check' => $result->thingsToCheck,
                'policy_review_needed' => $result->policyReviewNeeded,
                'policy_reason' => $result->policyReason,
                'sensitive' => $result->sensitive,
                'recurrence' => $recurrence,
                'input_tokens' => $meta['input_tokens'] ?? null,
                'output_tokens' => $meta['output_tokens'] ?? null,
                'latency_ms' => isset($meta['latency_ms']) ? (int) round((float) $meta['latency_ms']) : null,
                'contract_valid' => $result->contractValid,
                'failure_reason' => $result->failureReason,
                'analyzed_at' => now(),
                'review_occurred_at' => $this->reviewDate($review),
            ],
        );
    }

    /**
     * The stable corpus timestamp for a review: when the review happened.
     */
    public function reviewDate(Review $review): Carbon
    {
        foreach ([$review->reviewed_at, $review->first_seen_at, $review->created_at] as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }

            $parsed = rescue(fn (): Carbon => Carbon::parse($candidate), null, false);
            if ($parsed instanceof Carbon) {
                return $parsed;
            }
        }

        return now();
    }

    public function deleteFor(Review $review, string $promptVersion): void
    {
        CustomerIssueAnalysis::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->where('prompt_version', $promptVersion)
            ->delete();
    }

    /**
     * Occurrences of one primary issue at a location, in the windows that end
     * at $anchor (the review's own date).
     *
     * @return array{anchor: string, last_30_days: int, previous_30_days: int, last_90_days: int}
     */
    public function occurrences(
        int $locationId,
        string $primaryIssueCode,
        Carbon $anchor,
        ?int $excludeReviewId = null,
    ): array {
        /*
         * "No specific issue identified" is the absence of an issue, not a
         * recurring one: it never produces a recurrence signal.
         */
        if ($primaryIssueCode === CustomerIssueCode::NO_SPECIFIC_ISSUE) {
            return [
                'anchor' => $anchor->toDateString(),
                'last_30_days' => 0,
                'previous_30_days' => 0,
                'last_90_days' => 0,
            ];
        }

        $base = fn (): Builder => $this->windowQuery($locationId, $excludeReviewId)
            ->where('customer_issue_analyses.primary_issue_code', $primaryIssueCode);

        return [
            'anchor' => $anchor->toDateString(),
            'last_30_days' => (int) $this->countBetween($base(), $anchor->copy()->subDays(30), $anchor)->sum(),
            'previous_30_days' => (int) $this->countBetween($base(), $anchor->copy()->subDays(60), $anchor->copy()->subDays(30))->sum(),
            'last_90_days' => (int) $this->countBetween($base(), $anchor->copy()->subDays(90), $anchor)->sum(),
        ];
    }

    /**
     * Issue history for one location inside a window ending at the anchor,
     * excluding the review currently being analyzed.
     *
     * @return array<string, int>
     */
    public function issueCountsForLocation(int $locationId, Carbon $anchor, int $days = 90, ?int $excludeReviewId = null): array
    {
        return $this->countBetween(
            $this->windowQuery($locationId, $excludeReviewId)->where('customer_issue_analyses.needs_business_action', true),
            $anchor->copy()->subDays($days),
            $anchor,
        )->all();
    }

    /**
     * Corpus-level recurrence for one location anchored on a fixed date.
     *
     * This is the benchmark view: it depends only on the persisted corpus and
     * the chosen as-of date, never on processing order.
     *
     * @return array{as_of: string, window_days: int, counts: array<string, array{last_30_days: int, previous_30_days: int, last_90_days: int, trend: string, delta: int}>}
     */
    public function corpusWindows(int $locationId, Carbon $asOf, int $windowDays = 90): array
    {
        $codes = $this->countBetween(
            /*
             * Recurrence counts how often an issue was IDENTIFIED, independent
             * of whether the manager had to act on that particular review, so
             * the same rule applies to the per-review and corpus views.
             * "No specific issue" rows are excluded: they are absence of an
             * issue, not a recurring one.
             */
            $this->windowQuery($locationId)
                ->where('customer_issue_analyses.primary_issue_code', '!=', CustomerIssueCode::NO_SPECIFIC_ISSUE),
            $asOf->copy()->subDays($windowDays),
            $asOf,
        );

        $counts = [];
        foreach ($codes as $code => $total) {
            $occurrences = $this->occurrences($locationId, (string) $code, $asOf);
            $delta = $occurrences['last_30_days'] - $occurrences['previous_30_days'];

            $counts[(string) $code] = [
                'last_30_days' => $occurrences['last_30_days'],
                'previous_30_days' => $occurrences['previous_30_days'],
                'last_90_days' => $occurrences['last_90_days'],
                'trend' => $delta > 0 ? 'rising' : ($delta < 0 ? 'falling' : 'flat'),
                'delta' => $delta,
            ];
        }

        return [
            'as_of' => $asOf->toDateString(),
            'window_days' => $windowDays,
            'counts' => $counts,
        ];
    }

    /**
     * @return Collection<int, CustomerIssueAnalysis>
     */
    public function forLocation(int $locationId, int $days = 90): Collection
    {
        return CustomerIssueAnalysis::query()
            ->where('location_id', $locationId)
            ->where('analyzed_at', '>=', now()->subDays($days))
            ->orderByDesc('analyzed_at')
            ->get();
    }

    private function countBetween(Builder $query, Carbon $from, Carbon $to): Collection
    {
        return $query
            ->whereBetween('customer_issue_analyses.review_occurred_at', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->selectRaw('customer_issue_analyses.primary_issue_code, COUNT(*) as total')
            ->groupBy('customer_issue_analyses.primary_issue_code')
            ->orderByDesc('total')
            ->pluck('total', 'customer_issue_analyses.primary_issue_code')
            ->map(fn (mixed $total): int => (int) $total);
    }

    private function windowQuery(int $locationId, ?int $excludeReviewId = null): Builder
    {
        return CustomerIssueAnalysis::query()
            ->where('customer_issue_analyses.location_id', $locationId)
            /*
             * Step 26B.2 — every review contributes exactly once, through its
             * NEWEST valid analysis. A review re-analyzed by a newer prompt
             * version replaces its own earlier row instead of being counted
             * twice, while a review that has only an older row still counts:
             * recurrence stays complete even when a calibration run re-analyzes
             * only the currently visible issues.
             */
            ->where('customer_issue_analyses.contract_valid', true)
            ->whereNotNull('customer_issue_analyses.review_occurred_at')
            ->whereIn('customer_issue_analyses.id', fn ($query) => $query
                ->selectRaw('MAX(id)')
                ->from('customer_issue_analyses')
                ->where('location_id', $locationId)
                ->where('contract_valid', true)
                ->groupBy('review_id'))
            ->when($excludeReviewId !== null, fn (Builder $query): Builder => $query->where('customer_issue_analyses.review_id', '!=', $excludeReviewId));
    }
}
