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

#[Signature('greplio:regenerate-review-replies {--tenant=} {--location-id=} {--only-failing-quality} {--only-missing} {--dry-run}')]
#[Description('Regenerate low-quality AI review reply drafts without touching published or manually edited drafts.')]
class GreplioRegenerateReviewRepliesCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        if ((bool) $this->option('only-failing-quality') && (bool) $this->option('only-missing')) {
            $this->error('Use either --only-failing-quality or --only-missing, not both.');

            return self::INVALID;
        }

        if ((bool) $this->option('only-missing')) {
            return $this->regenerateMissing($reviewReplyDraftService);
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
            }
        });

        $this->info("Reviews considered: {$considered}");
        $this->info("Missing eligible reviews matched: {$matched}");
        $this->info("Reply drafts created: {$regenerated}");
        $this->info("Reviews skipped: {$skipped}");

        return self::SUCCESS;
    }
}
