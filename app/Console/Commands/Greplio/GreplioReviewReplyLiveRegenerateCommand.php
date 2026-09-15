<?php

namespace App\Console\Commands\Greplio;

use App\Constants\ReviewReplyPublishStatus;
use App\Jobs\Greplio\GenerateReviewReplyDraftJob;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\Forensics\ReviewReplyLiveArchiveService;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

#[Signature('greplio:review-reply-live-regenerate {--tenant= : Tenant id (required)} {--batch=40 : Reviews dispatched per wave} {--max-attempts=3 : Waves/re-dispatches allowed for reviews that stay incomplete} {--poll-seconds=20 : Seconds between queue polls} {--workers=1 : Concurrent workers processing the queue (reported only)} {--runtime-file= : Where to write the runtime facts JSON} {--dry-run : Show the plan without dispatching anything}')]
#[Description('Step 25C.0 — queue the production review-reply intelligence regeneration for every eligible review of one tenant and track it to completion. Draft-only; never publishes.')]
class GreplioReviewReplyLiveRegenerateCommand extends Command
{
    private const TRIGGER = ReviewReplyLiveArchiveService::LIVE_TRIGGER;

    public function handle(ReviewReplyDraftService $drafts): int
    {
        $tenantId = (int) $this->option('tenant');

        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::INVALID;
        }

        $batchSize = max(1, (int) $this->option('batch'));
        $maxAttempts = max(1, (int) $this->option('max-attempts'));
        $pollSeconds = max(5, (int) $this->option('poll-seconds'));
        $dryRun = (bool) $this->option('dry-run');
        $startedAt = now();
        $startedTimestamp = microtime(true);

        $reviews = Review::query()
            ->where('tenant_id', $tenantId)
            ->with(['replyDrafts' => fn ($query) => $query->orderByDesc('id')])
            ->orderBy('id')
            ->get();

        $eligible = [];
        $skippedPublished = [];
        $skippedDomain = [];

        foreach ($reviews as $review) {
            $draft = $review->replyDrafts->first();

            $draftPublishStatus = data_get($draft, 'publish_status');
            $draftPublishedAt = data_get($draft, 'published_at');

            if ($draft !== null && ($draftPublishStatus === ReviewReplyPublishStatus::PUBLISHED || $draftPublishedAt !== null)) {
                $skippedPublished[] = [
                    'review_id' => $review->id,
                    'draft_id' => data_get($draft, 'id'),
                    'reason' => 'published_suggested_reply_is_protected: the canonical regeneration rules refuse to overwrite a published draft, and the external Google owner reply is never touched',
                ];

                continue;
            }

            if ($review->has_owner_answer && $review->owner_answer !== null && $draft === null) {
                // Canonical domain rule: a review that already carries a public
                // owner reply needs no new suggestion unless a draft exists.
                $skippedDomain[] = [
                    'review_id' => $review->id,
                    'reason' => 'owner_answer_without_existing_draft',
                ];

                continue;
            }

            $eligible[] = $review->id;
        }

        $this->line('TOTAL_REVIEWS: '.$reviews->count());
        $this->line('TOTAL_ELIGIBLE: '.count($eligible));
        $this->line('SKIPPED_PUBLISHED_STATE: '.count($skippedPublished));
        $this->line('SKIPPED_DOMAIN_RULE: '.count($skippedDomain));

        if ($dryRun) {
            return self::SUCCESS;
        }

        $queued = 0;
        $retried = 0;
        $locksReleased = 0;
        $alreadyCompletedAtStart = count(array_filter($eligible, fn (int $reviewId): bool => $this->regeneratedInThisRun($reviewId)));

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            // Resumable: every attempt only picks up reviews that do not yet
            // carry a reply from this regeneration run, so re-running the
            // command after an interruption never pays twice for a finished
            // review and an interrupted batch can simply be started again.
            $pending = array_values(array_filter($eligible, fn (int $reviewId): bool => ! $this->regeneratedInThisRun($reviewId)));

            if ($pending === []) {
                break;
            }

            if ($attempt > 1) {
                $retried += count($pending);
                $this->line('RETRY WAVE '.$attempt.': '.count($pending).' reviews still incomplete.');
            }

            foreach (array_chunk($pending, $batchSize) as $wave => $chunk) {
                foreach ($chunk as $reviewId) {
                    $review = $reviews->firstWhere('id', $reviewId);

                    if ($review === null) {
                        continue;
                    }

                    /*
                     * ShouldBeUnique is the duplicate-job protection the whole
                     * product relies on, and it is held for up to an hour. When
                     * an earlier wave was purged (for example to stop a
                     * duplicate dispatch storm) the lock outlives its job, and
                     * the next dispatch for that review is dropped silently.
                     * The batch runner therefore clears its own stale lock
                     * before dispatching, and reports how many it cleared, so a
                     * resumed run can never look "queued" while doing nothing.
                     */
                    if ($this->releaseStaleUniqueLock($reviewId)) {
                        $locksReleased++;
                    }

                    // Uses the canonical queue entry point: tenant-scoped review,
                    // the existing duplicate-job protection and force=true, which
                    // is exactly what the Reviews UI "Generate reply" action does.
                    $drafts->queueDraftForReview($review, self::TRIGGER, force: true);
                    $queued++;
                }

                $this->line(sprintf(
                    'wave %d/%d: dispatched %d (queue=%d)',
                    $attempt,
                    count(array_chunk($pending, $batchSize)),
                    count($chunk),
                    $this->queueDepth(),
                ));

                $this->waitForQueue($pollSeconds);
            }
        }

        $completed = 0;
        $failedReviews = [];

        foreach ($eligible as $reviewId) {
            $this->regeneratedInThisRun($reviewId) ? $completed++ : $failedReviews[] = $reviewId;
        }

        $elapsed = microtime(true) - $startedTimestamp;
        $runtime = [
            'stage' => 'live_step25c0',
            'started_at_utc' => $startedAt->toDateTimeString(),
            'finished_at_utc' => now()->toDateTimeString(),
            'total_reviews' => $reviews->count(),
            'total_eligible' => count($eligible),
            'queued' => $queued,
            'already_completed_at_start' => $alreadyCompletedAtStart,
            'completed' => $completed,
            'failed' => count($failedReviews),
            'failed_review_ids' => $failedReviews,
            'skipped' => count($skippedPublished) + count($skippedDomain),
            'skipped_published_state' => count($skippedPublished),
            'skipped_domain_rule' => count($skippedDomain),
            'skipped_details' => [...$skippedPublished, ...$skippedDomain],
            'retried' => $retried,
            'unique_locks_released' => $locksReleased,
            'workers' => (int) $this->option('workers'),
            'queue' => (string) config('queue.connections.redis-intelligence.queue'),
            'retry_after' => (int) config('queue.connections.redis-intelligence.retry_after'),
            'job_timeout' => (new GenerateReviewReplyDraftJob(0, true))->timeout,
            'horizon_timeout' => (int) config('horizon.defaults.supervisor-intelligence.timeout'),
            'total_runtime_seconds' => round($elapsed, 1),
            'engine' => (string) config('services.greplio.review_reply_engine'),
            'provider' => (string) config('services.greplio.ai_manager.provider'),
            'model' => (string) config('services.greplio.ai_manager.providers.deepseek.model'),
            'protocol' => (string) config('services.greplio.ai_manager.providers.deepseek.protocol'),
            'max_generations' => (int) config('services.greplio.ai_manager.tasks.review_reply.max_generations'),
            'reasoning_effort' => (string) config('services.greplio.ai_manager.tasks.review_reply.reasoning_effort'),
            'horizon_status' => $this->horizonStatus(),
            'queue_summary' => $this->queueSummary(),
            'repository_state' => $this->repositoryState(),
        ];

        $runtimeFile = (string) $this->option('runtime-file');

        if ($runtimeFile !== '') {
            File::ensureDirectoryExists(dirname($runtimeFile), 0755, true);
            File::put($runtimeFile, json_encode($runtime, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }

        $this->info(json_encode([
            'TOTAL_REVIEWS' => $runtime['total_reviews'],
            'TOTAL_ELIGIBLE' => $runtime['total_eligible'],
            'QUEUED' => $runtime['queued'],
            'COMPLETED' => $runtime['completed'],
            'FAILED' => $runtime['failed'],
            'SKIPPED_PUBLISHED_STATE' => $runtime['skipped_published_state'],
            'SKIPPED_DOMAIN_RULE' => $runtime['skipped_domain_rule'],
            'RETRIED' => $runtime['retried'],
            'TOTAL_RUNTIME_SECONDS' => $runtime['total_runtime_seconds'],
        ], JSON_PRETTY_PRINT));

        return $failedReviews === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Releases a unique-job lock left behind by a job that will never run
     * (purged from the queue, or its worker killed).
     */
    private function releaseStaleUniqueLock(int $reviewId): bool
    {
        $job = new GenerateReviewReplyDraftJob($reviewId, true);
        $lock = Cache::lock(UniqueLock::getKey($job), $job->uniqueFor);

        if ($lock->get()) {
            $lock->release();

            return false;
        }

        $lock->forceRelease();

        return true;
    }

    /**
     * A review counts as completed when its visible draft carries an intelligence
     * reply written by this regeneration run.
     *
     * The run is identified by the generation trigger recorded in the draft
     * metadata rather than by a timestamp: the database stores UTC while the
     * application runs in its own timezone, so comparing "now" with
     * `updated_at` is unreliable — and a durable marker also makes the batch
     * resumable across restarts.
     */
    private function regeneratedInThisRun(int $reviewId): bool
    {
        $draft = ReviewReplyDraft::query()
            ->where('review_id', $reviewId)
            ->orderByDesc('id')
            ->first();

        if ($draft === null || $draft->source !== 'review_reply_intelligence') {
            return false;
        }

        $provenance = data_get($draft->metadata, 'review_reply_intelligence');

        if (! is_array($provenance) || blank($provenance['generated_at'] ?? null)) {
            return false;
        }

        return data_get($draft->metadata, 'generation_trigger') === self::TRIGGER;
    }

    /**
     * Queue depth through the queue API (never by hand-building Redis keys, which
     * silently reads a different key once the connection prefix is applied).
     */
    private function queueDepth(): int
    {
        try {
            $queue = Queue::connection($this->queueConnection());

            return (int) $queue->pendingSize($this->queueName());
        } catch (\Throwable) {
            return -1;
        }
    }

    private function waitForQueue(int $pollSeconds): void
    {
        $idlePolls = 0;

        while ($idlePolls < 2) {
            sleep($pollSeconds);
            $depth = $this->queueDepth();
            $reserved = $this->reservedCount();

            if ($depth <= 0 && $reserved <= 0) {
                $idlePolls++;
            } else {
                $idlePolls = 0;
            }
        }
    }

    private function reservedCount(): int
    {
        try {
            return (int) Queue::connection($this->queueConnection())->reservedSize($this->queueName());
        } catch (\Throwable) {
            return 0;
        }
    }

    private function queueConnection(): string
    {
        $connection = (new GenerateReviewReplyDraftJob(0, true))->connection;

        return is_string($connection) && $connection !== '' ? $connection : (string) config('queue.default');
    }

    private function queueName(): string
    {
        $queue = (new GenerateReviewReplyDraftJob(0, true))->queue;

        return is_string($queue) && $queue !== ''
            ? $queue
            : (string) config('queue.connections.redis-intelligence.queue');
    }

    private function horizonStatus(): string
    {
        $lines = [trim((string) shell_exec('date -u +"captured_at_utc: %Y-%m-%dT%H:%M:%SZ"'))];
        $lines[] = trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && php artisan horizon:status 2>&1'));
        $lines[] = '';
        $lines[] = trim((string) shell_exec('ps -eo pid,lstart,etime,args | grep -E "horizon:(supervisor|work)" | grep -v grep | grep -v "/other"'));

        return implode("\n", $lines);
    }

    private function queueSummary(): string
    {
        $depth = $this->queueDepth();
        $reserved = $this->reservedCount();

        return implode("\n", [
            'queue: '.config('queue.connections.redis-intelligence.queue'),
            'connection: redis-intelligence (redis connection: '.config('queue.connections.redis-intelligence.connection').')',
            'pending_at_capture: '.$depth,
            'reserved_at_capture: '.$reserved,
            'retry_after_seconds: '.config('queue.connections.redis-intelligence.retry_after'),
            'job_timeout_seconds: '.(new GenerateReviewReplyDraftJob(0, true))->timeout,
            'horizon_supervisor_timeout_seconds: '.config('horizon.defaults.supervisor-intelligence.timeout'),
            'failed_jobs_for_intelligence_queue: '.$this->failedJobCount(),
        ]);
    }

    private function failedJobCount(): int
    {
        try {
            return (int) DB::table('failed_jobs')
                ->where('queue', (string) config('queue.connections.redis-intelligence.queue'))
                ->count();
        } catch (\Throwable) {
            return -1;
        }
    }

    private function repositoryState(): string
    {
        return implode("\n", [
            'head: '.trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git rev-parse HEAD')),
            'branch: '.trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git branch --show-current')),
            '',
            'git status --short:',
            (string) shell_exec('cd '.escapeshellarg(base_path()).' && git status --short 2>/dev/null'),
        ]);
    }
}
