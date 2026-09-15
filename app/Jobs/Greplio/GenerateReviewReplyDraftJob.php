<?php

namespace App\Jobs\Greplio;

use App\Models\Review;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 25C — asynchronous preparation/generation of a suggested review reply.
 *
 * AI generation never runs while a customer page, slide-over or dashboard is
 * rendered: the Reviews UI queues this job, review sync already runs in the
 * queue, and this job runs the existing production draft service (which
 * resolves the configured engine: the review-reply intelligence engine or the
 * legacy generator).
 *
 * The job is unique per review, so a burst of clicks cannot pay for the same
 * generation twice; combined with the draft service's own per-review lock the
 * existing duplicate-job and eligibility protections are preserved.
 */
class GenerateReviewReplyDraftJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * One attempt: the engine already bounds its generations, and a retry would
     * pay for the whole loop again. Provider failures fall back to the safe
     * rule-based draft and are recorded in the draft metadata.
     */
    public int $tries = 1;

    /**
     * The bounded READY/REVISE loop can run several reasoning calls, so this job
     * is allowed to outlive a short worker timeout. Horizon's supervisor timeout
     * must be greater than or equal to this value.
     */
    public int $timeout = 900;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $reviewId,
        public bool $force = false,
        public string $trigger = 'queued',
    ) {
        // Dedicated queue + retry window (see config/queue.php and
        // config/horizon.php): the generation loop outlives the default
        // 90-second redis retry_after. The synchronous test/CLI drivers keep
        // their own connection so queued preparation stays inline there.
        if (config('queue.default') === 'redis') {
            $this->onConnection('redis-intelligence');
            $this->onQueue('review-intelligence');
        }
    }

    public function uniqueId(): string
    {
        return 'greplio:review-reply-draft:'.$this->reviewId;
    }

    public function handle(ReviewReplyDraftService $drafts): void
    {
        $review = Review::query()->find($this->reviewId);

        if ($review === null) {
            return;
        }

        try {
            $drafts->createDraftForReview($review, [
                'force' => $this->force,
                'generation_trigger' => $this->trigger,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Queued review reply draft generation failed.', [
                'review_id' => $this->reviewId,
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'trigger' => $this->trigger,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }
}
