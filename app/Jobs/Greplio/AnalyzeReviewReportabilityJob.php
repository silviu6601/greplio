<?php

namespace App\Jobs\Greplio;

use App\Models\Review;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use RuntimeException;

/**
 * Step 27B — analyze one review for reportability off the request path.
 *
 * Nothing customer-facing ever calls the AI provider while rendering. The job
 * is idempotent: a stable review/context/policy-pack fingerprint skips the paid
 * provider call when the stored analysis already answers the same question, and
 * a failed analysis is persisted as a retryable state before the queue retries
 * (a failure never becomes a reportable case).
 */
class AnalyzeReviewReportabilityJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 120;

    public int $timeout = 300;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $reviewId,
    ) {
        if (config('queue.default') === 'redis') {
            $this->onConnection('redis-intelligence');
            $this->onQueue('review-intelligence');
        }
    }

    public function uniqueId(): string
    {
        return 'greplio:reportability-analysis:'.$this->reviewId;
    }

    public function handle(ReportableReviewCaseService $cases): void
    {
        if (! $cases->enabled() || ! $cases->autoAnalyzeEnabled()) {
            return;
        }

        $review = Review::query()->find($this->reviewId);

        if ($review === null || $review->source_removed_at !== null) {
            return;
        }

        $case = $cases->analyze($review);

        if ($case->vnext_state === ReportableReviewCaseService::STATE_FAILED) {
            /*
             * The retryable failure is already persisted on the row. A queued
             * worker retries with backoff; an inline (sync-driver) execution has
             * no retry loop and must never break the review sync that dispatched
             * it, so the state is simply recorded for the next sync to retry.
             */
            if ($this->job instanceof SyncJob) {
                return;
            }

            throw new RuntimeException('reportability_analysis_retryable: '.($case->vnext_failure_reason ?? 'unknown'));
        }
    }
}
