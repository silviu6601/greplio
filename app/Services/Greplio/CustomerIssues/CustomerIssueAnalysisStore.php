<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Models\CustomerIssueAnalysis;
use App\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 26A — durable, normalized shadow results.
 *
 * Recurrence is calculated from THIS table (never from model memory or raw
 * text), so every count Greplio shows a customer is a database fact.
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
            ],
        );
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
     * Occurrences of one primary issue at a location, by window.
     *
     * @return array{last_30_days: int, previous_30_days: int, last_90_days: int}
     */
    public function occurrences(
        int $locationId,
        string $primaryIssueCode,
        Carbon $asOf,
        ?int $excludeReviewId = null,
    ): array {
        $base = fn (): Builder => CustomerIssueAnalysis::query()
            ->where('location_id', $locationId)
            ->where('primary_issue_code', $primaryIssueCode)
            ->where('contract_valid', true)
            ->when($excludeReviewId !== null, fn ($query) => $query->where('review_id', '!=', $excludeReviewId));

        return [
            'last_30_days' => $base()->where('analyzed_at', '>=', $asOf->copy()->subDays(30))->count(),
            'previous_30_days' => $base()
                ->where('analyzed_at', '<', $asOf->copy()->subDays(30))
                ->where('analyzed_at', '>=', $asOf->copy()->subDays(60))
                ->count(),
            'last_90_days' => $base()->where('analyzed_at', '>=', $asOf->copy()->subDays(90))->count(),
        ];
    }

    /**
     * Known issue history for one location, newest first, excluding the review
     * currently being analyzed.
     *
     * @return array<string, int>
     */
    public function issueCountsForLocation(int $locationId, int $days = 90, ?int $excludeReviewId = null): array
    {
        return CustomerIssueAnalysis::query()
            ->where('location_id', $locationId)
            ->where('contract_valid', true)
            ->where('needs_business_action', true)
            ->where('analyzed_at', '>=', now()->subDays($days))
            ->when($excludeReviewId !== null, fn ($query) => $query->where('review_id', '!=', $excludeReviewId))
            ->selectRaw('primary_issue_code, COUNT(*) as total')
            ->groupBy('primary_issue_code')
            ->orderByDesc('total')
            ->pluck('total', 'primary_issue_code')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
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
}
