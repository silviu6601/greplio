<?php

namespace App\Jobs\Greplio;

use App\Constants\CustomerIssueCode;
use App\Models\CustomerIssueAnalysis;
use App\Models\Review;
use App\Services\Greplio\CustomerIssues\CustomerIssueContextFingerprint;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\CustomerIssues\CustomerIssueMaterializer;
use App\Services\Greplio\CustomerIssues\CustomerRecoveryPlaybookService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use RuntimeException;

/**
 * Step 26B — analyze one synced review for Customer Issues, off the request
 * path. Nothing customer-facing ever calls the AI provider while rendering.
 *
 * The job is idempotent: a stable review/context fingerprint skips the paid
 * provider call when the stored analysis already answers the same question, and
 * a failed analysis is persisted as a retryable state before the queue retries.
 * Provider and model always come from GreplioAiRouter configuration.
 */
class AnalyzeCustomerIssueJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * A failed analysis is persisted (contract_valid = false + failure reason)
     * and then retried with backoff, so a temporary provider outage does not
     * silently drop a review from Customer Issues.
     */
    public int $tries = 3;

    public int $backoff = 120;

    /**
     * One reasoning call bounded by the engine; the row is persisted either way.
     */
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
        return 'greplio:customer-issue-analysis:'.$this->reviewId;
    }

    public function handle(
        CustomerIssueIntelligenceEngine $engine,
        CustomerIssueMaterializer $materializer,
        CustomerRecoveryPlaybookService $playbook,
        CustomerIssueContextFingerprint $fingerprint,
    ): void {
        if (! config('services.greplio.customer_issues.enabled', true)) {
            return;
        }

        $review = Review::query()->find($this->reviewId);

        if ($review === null || $review->source_removed_at !== null) {
            return;
        }

        $playbookVersion = $playbook->current()['version'] ?? null;
        $contextFingerprint = $fingerprint->for($review, $playbookVersion);
        $stored = $this->storedAnalysis($review);

        if (
            $stored !== null
            && $stored->contract_valid
            && $stored->context_fingerprint === $contextFingerprint
        ) {
            $materializer->materialize($review, $this->issueAnalysis($stored));

            return;
        }

        $result = $engine->analyze($review);
        $persisted = $this->storedAnalysis($review);

        if ($persisted !== null) {
            $persisted->forceFill(['context_fingerprint' => $contextFingerprint])->save();
        }

        if (! $result->contractValid) {
            /*
             * The failed attempt is already persisted (contract_valid = false
             * with a failure reason). A queued worker retries it with backoff;
             * an inline (sync-driver) execution has no retry loop and must never
             * break the review sync that dispatched it, so the state is simply
             * recorded and the next sync or reconciliation retries it.
             */
            if ($this->job instanceof SyncJob) {
                return;
            }

            throw new RuntimeException('customer_issue_analysis_retryable: '.($result->failureReason ?? 'unknown'));
        }

        $materializer->materialize($review, $this->issueAnalysis($persisted));
    }

    private function storedAnalysis(Review $review): ?CustomerIssueAnalysis
    {
        return CustomerIssueAnalysis::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->orderByDesc('id')
            ->first();
    }

    private function issueAnalysis(?CustomerIssueAnalysis $analysis): ?CustomerIssueAnalysis
    {
        if ($analysis === null || ! $analysis->contract_valid) {
            return null;
        }

        return $analysis->primary_issue_code === CustomerIssueCode::NO_SPECIFIC_ISSUE ? null : $analysis;
    }
}
