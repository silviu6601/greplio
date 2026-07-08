<?php

namespace App\Console\Commands;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:regenerate-review-replies {--tenant=} {--location-id=} {--only-failing-quality} {--only-missing} {--only-failed} {--failed-reason=} {--dry-run}')]
#[Description('Regenerate low-quality AI review reply drafts without touching published or manually edited drafts.')]
class GreplioRegenerateReviewRepliesCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $exclusiveOptions = array_filter([
            'only-failing-quality' => (bool) $this->option('only-failing-quality'),
            'only-missing' => (bool) $this->option('only-missing'),
            'only-failed' => (bool) $this->option('only-failed'),
        ]);

        if (count($exclusiveOptions) > 1) {
            $this->error('Use only one of --only-failing-quality, --only-missing, or --only-failed.');

            return self::INVALID;
        }

        if ((bool) $this->option('only-missing')) {
            return $this->regenerateMissing($reviewReplyDraftService);
        }

        if ((bool) $this->option('only-failed')) {
            return $this->regenerateFailed($reviewReplyDraftService);
        }

        $query = ReviewReplyDraft::query()
            ->with(['review', 'analysisResult', 'events'])
            ->whereIn('status', [
                ReviewReplyDraftStatus::DRAFT,
                ReviewReplyDraftStatus::PENDING_REVIEW,
                ReviewReplyDraftStatus::NEEDS_APPROVAL,
                ReviewReplyDraftStatus::APPROVED,
                ReviewReplyDraftStatus::NEEDS_CHANGES,
            ])
            ->where(function ($query): void {
                $query->where('source', 'openai_v2')
                    ->orWhere('generator_slug', 'openai_v2')
                    ->orWhere('metadata->ai_attempted', true);
            })
            ->where(function ($query): void {
                $query->whereNull('publish_status')
                    ->orWhere('publish_status', '!=', ReviewReplyPublishStatus::PUBLISHED);
            })
            ->whereDoesntHave('events', function ($query): void {
                $query->where('event_type', ReviewReplyDraftEventType::DRAFT_EDITED);
            })
            ->orderBy('id');

        if (filled($this->option('tenant'))) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        if (filled($this->option('location-id'))) {
            $query->where('location_id', (int) $this->option('location-id'));
        }

        if ((bool) $this->option('only-failing-quality')) {
            $query->where('publish_status', ReviewReplyPublishStatus::READY_TO_PUBLISH);
        }

        $considered = 0;
        $matched = 0;
        $regenerated = 0;
        $skipped = 0;

        $query->chunkById(100, function ($drafts) use ($reviewReplyDraftService, &$considered, &$matched, &$regenerated, &$skipped): void {
            foreach ($drafts as $draft) {
                $considered++;
                $qualityEvaluation = $reviewReplyDraftService->qualityEvaluationForDraft($draft);

                $shouldRegenerate = (bool) $this->option('only-failing-quality')
                    ? ($qualityEvaluation?->passed === false)
                    : $reviewReplyDraftService->shouldRegenerateLowQualityDraft($draft);

                if (! $shouldRegenerate) {
                    $skipped++;

                    continue;
                }

                $matched++;
                $reasonText = $qualityEvaluation === null
                    ? 'legacy low-quality match'
                    : implode(', ', $qualityEvaluation->reasons);
                $this->line(sprintf(
                    'Review %d selected: %s',
                    $draft->review_id,
                    $reasonText !== '' ? $reasonText : 'quality threshold failed'
                ));

                if ($this->option('dry-run')) {
                    continue;
                }

                $review = $draft->review;

                if ($review === null) {
                    $skipped++;

                    continue;
                }

                if ($draft->analysisResult !== null) {
                    $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($draft->analysisResult, true);
                } else {
                    $reviewReplyDraftService->createDraftForReview($review, ['force' => true]);
                }

                $regenerated++;
                $this->batchDelay();
            }
        });

        $this->info("Drafts considered: {$considered}");
        $this->info("Low-quality drafts matched: {$matched}");
        $this->info("Drafts regenerated: {$regenerated}");
        $this->info("Drafts skipped: {$skipped}");

        return self::SUCCESS;
    }

    private function regenerateMissing(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $query = Review::query()
            ->with(['location', 'latestAnalysisResult'])
            ->whereDoesntHave('replyDrafts')
            ->where(function ($query): void {
                $query->where('is_answered', false)
                    ->where('has_owner_answer', false)
                    ->whereNull('owner_answer')
                    ->whereNull('owner_reply_text');
            })
            ->orderBy('id');

        if (filled($this->option('tenant'))) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        if (filled($this->option('location-id'))) {
            $query->where('location_id', (int) $this->option('location-id'));
        }

        $considered = 0;
        $matched = 0;
        $regenerated = 0;
        $skipped = 0;

        $query->chunkById(100, function ($reviews) use ($reviewReplyDraftService, &$considered, &$matched, &$regenerated, &$skipped): void {
            foreach ($reviews as $review) {
                $considered++;
                $analysisResult = $review->latestAnalysisResult;

                if ($analysisResult !== null && ! $analysisResult->reply_needed) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped: analysis says no reply needed', $review->id));

                    continue;
                }

                $matched++;
                $this->line(sprintf(
                    'Review %d selected: missing eligible reply draft%s',
                    $review->id,
                    $analysisResult === null ? ' with no analysis result' : ''
                ));

                if ($this->option('dry-run')) {
                    continue;
                }

                $draft = $reviewReplyDraftService->createDraftForReview($review);

                if ($draft === null) {
                    $skipped++;

                    continue;
                }

                $regenerated++;
                $this->batchDelay();
            }
        });

        $this->info("Reviews considered: {$considered}");
        $this->info("Missing eligible reviews matched: {$matched}");
        $this->info("Reply drafts created: {$regenerated}");
        $this->info("Reviews skipped: {$skipped}");

        return self::SUCCESS;
    }

    private function regenerateFailed(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $query = ReviewReplyDraft::query()
            ->with(['review', 'analysisResult', 'events'])
            ->where(function ($query): void {
                $query->where('metadata->ai_failed', true)
                    ->orWhereNotNull('metadata->failure_reason')
                    ->orWhere('publish_status', ReviewReplyPublishStatus::FAILED);
            })
            ->whereNotIn('status', [
                ReviewReplyDraftStatus::REJECTED,
                ReviewReplyDraftStatus::ARCHIVED,
            ])
            ->where(function ($query): void {
                $query->whereNull('publish_status')
                    ->orWhereNotIn('publish_status', [
                        ReviewReplyPublishStatus::PUBLISHED,
                        ReviewReplyPublishStatus::PUBLISH_BLOCKED,
                    ]);
            })
            ->whereDoesntHave('events', function ($query): void {
                $query->where('event_type', ReviewReplyDraftEventType::DRAFT_EDITED);
            })
            ->orderBy('id');

        if (filled($this->option('tenant'))) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        if (filled($this->option('location-id'))) {
            $query->where('location_id', (int) $this->option('location-id'));
        }

        if (filled($this->option('failed-reason'))) {
            $query->where('metadata->failure_reason', (string) $this->option('failed-reason'));
        }

        $considered = 0;
        $matched = 0;
        $regenerated = 0;
        $skipped = 0;

        $query->chunkById(50, function ($drafts) use ($reviewReplyDraftService, &$considered, &$matched, &$regenerated, &$skipped): void {
            foreach ($drafts as $draft) {
                $considered++;
                $reason = (string) ($draft->metadata['failure_reason'] ?? $draft->publish_blocked_reason ?? 'generation_failed');
                $review = $draft->review;

                if ($review === null) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped', $draft->review_id));

                    continue;
                }

                if ($this->reviewHasOwnerAnswer($review)) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped', $review->id));

                    continue;
                }

                $matched++;
                $retryability = $this->retryableFailureReason($reason) ? 'retryable' : 'non-retryable';
                $this->line(sprintf(
                    'Review %d selected: failed generation reason %s (%s)',
                    $review->id,
                    $reason,
                    $retryability,
                ));

                if ($this->option('dry-run')) {
                    $this->line(sprintf('Review %d skipped', $review->id));

                    continue;
                }

                if ($draft->analysisResult !== null) {
                    $updatedDraft = $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($draft->analysisResult, true);
                } else {
                    $updatedDraft = $reviewReplyDraftService->createDraftForReview($review, ['force' => true]);
                }

                if ($updatedDraft === null) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped', $review->id));

                    continue;
                }

                $regenerated++;
                $this->line(sprintf('Review %d %s', $review->id, $this->regenerationResult($updatedDraft)));
                $this->batchDelay();
            }
        });

        $this->info("Failed drafts considered: {$considered}");
        $this->info("Failed eligible drafts matched: {$matched}");
        $this->info("Failed drafts regenerated: {$regenerated}");
        $this->info("Failed drafts skipped: {$skipped}");

        return self::SUCCESS;
    }

    private function reviewHasOwnerAnswer(Review $review): bool
    {
        return $review->has_owner_answer
            || $review->is_answered
            || filled($review->owner_answer)
            || filled($review->owner_reply_text);
    }

    private function retryableFailureReason(string $reason): bool
    {
        return in_array($reason, ['openai_429_rate_limit', 'openai_429_unknown', 'openai_5xx', 'openai_timeout', 'openai_network_error'], true);
    }

    private function regenerationResult(ReviewReplyDraft $draft): string
    {
        if (($draft->metadata['ai_failed'] ?? false) === true || $draft->publish_status === ReviewReplyPublishStatus::FAILED) {
            return 'still_failed';
        }

        if (($draft->metadata['fallback_used'] ?? false) === true) {
            return 'fallback_reply_saved';
        }

        if (filled($draft->draft_text)) {
            return 'generated_reply_saved';
        }

        return 'still_failed';
    }

    private function batchDelay(): void
    {
        $delayMs = (int) config('services.greplio.openai_reply_batch_delay_ms', 0);

        if ($delayMs <= 0) {
            return;
        }

        usleep(min($delayMs, 60000) * 1000);
    }
}
