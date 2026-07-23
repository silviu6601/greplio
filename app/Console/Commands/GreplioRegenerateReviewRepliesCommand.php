<?php

namespace App\Console\Commands;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:regenerate-review-replies
    {--tenant= : Tenant id}
    {--location= : Location id}
    {--location-id= : Backward-compatible location id}
    {--all-eligible : Regenerate ready, missing, failed, and fallback suggestions}
    {--only-ready : Regenerate existing ready suggestions}
    {--only-missing : Generate missing suggestions}
    {--only-failed : Regenerate failed or fallback suggestions}
    {--only-fallback : Regenerate fallback suggestions}
    {--only-provider-disabled : Regenerate only fallback rows with fallback_reason=provider_disabled}
    {--only-ai : Regenerate AI suggestions}
    {--only-unknown : Regenerate unknown or legacy suggestions}
    {--only-rating-only : Restrict to rating-only reviews}
    {--only-written : Restrict to written reviews}
    {--only-quality-issues : Regenerate only suggestions with audit quality issues}
    {--only-failing-quality : Backward-compatible low-quality ready filter}
    {--failed-reason= : Restrict failed drafts by metadata failure reason}
    {--review= : Review id}
   {--include-manual : Include manually edited drafts}
   {--include-published : (No-op, kept for compat) Published rows are always included by default}
   {--overwrite-all-local : Dangerous admin QA mode: overwrite every tenant-local suggested reply/draft without publishing to Google}
   {--no-provider : Force local fallback generation without calling the AI provider}
   {--force : Replace eligible existing generated suggestions}
    {--dry-run : Show what would change without writing}')]
#[Description('Regenerate natural review reply suggestions without touching published or manually edited drafts by default.')]
class GreplioRegenerateReviewRepliesCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $this->printGenerationConfiguration();

        if ((bool) $this->option('overwrite-all-local')) {
            return $this->overwriteAllLocal($reviewReplyDraftService);
        }

        $exclusiveOptions = array_filter([
            'all-eligible' => (bool) $this->option('all-eligible'),
            'only-ready' => (bool) $this->option('only-ready'),
            'only-missing' => (bool) $this->option('only-missing'),
            'only-failed' => (bool) $this->option('only-failed'),
            'only-fallback' => (bool) $this->option('only-fallback'),
            'only-provider-disabled' => (bool) $this->option('only-provider-disabled'),
            'only-ai' => (bool) $this->option('only-ai'),
            'only-unknown' => (bool) $this->option('only-unknown'),
            'only-quality-issues' => (bool) $this->option('only-quality-issues') || (bool) $this->option('only-failing-quality'),
        ]);

        if (count($exclusiveOptions) > 1) {
            $this->error('Use only one of --all-eligible, --only-ready, --only-missing, --only-failed, --only-fallback, --only-provider-disabled, --only-ai, --only-unknown, or --only-quality-issues.');

            return self::INVALID;
        }

        if ((bool) $this->option('only-missing')) {
            return $this->regenerateMissing($reviewReplyDraftService);
        }

        if ((bool) $this->option('only-failed')) {
            return $this->regenerateFailed($reviewReplyDraftService);
        }

        if (
            (bool) $this->option('all-eligible')
            || (bool) $this->option('only-ready')
            || (bool) $this->option('only-fallback')
            || (bool) $this->option('only-provider-disabled')
            || (bool) $this->option('only-ai')
            || (bool) $this->option('only-unknown')
            || (bool) $this->option('only-quality-issues')
            || (bool) $this->option('only-failing-quality')
        ) {
            return $this->regenerateAllEligible($reviewReplyDraftService);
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
            ->orderBy('id');

        if (! (bool) $this->option('include-manual')) {
            $query->whereDoesntHave('events', function ($query): void {
                $query->where('event_type', ReviewReplyDraftEventType::DRAFT_EDITED);
            });
        }

        if (filled($this->option('tenant'))) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        if ($this->locationOption() !== null) {
            $query->where('location_id', $this->locationOption());
        }

        if ($this->reviewOption() !== null) {
            $query->where('review_id', $this->reviewOption());
        }

        if ((bool) $this->option('only-ready') || (bool) $this->option('only-failing-quality')) {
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

                if ($draft->review !== null && $this->reviewHasOwnerAnswer($draft->review)) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped: already has a published Google owner reply', $draft->review_id));

                    continue;
                }

                if (! $this->matchesReviewTextFilter($draft->review)) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped: review text filter', $draft->review_id));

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
                    $this->printDryRunPreview($reviewReplyDraftService, $draft->review, $draft);

                    continue;
                }

                $review = $draft->review;

                if ($review === null) {
                    $skipped++;

                    continue;
                }

                if ($draft->analysisResult !== null) {
                    $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($draft->analysisResult, true, $this->generationOptions(forceAi: true));
                } else {
                    $reviewReplyDraftService->createDraftForReview($review, $this->generationOptions(forceAi: true));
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

    private function regenerateAllEligible(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $query = Review::query()
            ->with(['location', 'latestAnalysisResult', 'replyDrafts.events', 'replyDrafts.analysisResult'])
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

        if ($this->locationOption() !== null) {
            $query->where('location_id', $this->locationOption());
        }

        if ($this->reviewOption() !== null) {
            $query->whereKey($this->reviewOption());
        }

        $considered = 0;
        $matched = 0;
        $regenerated = 0;
        $summary = $this->emptySummary();

        $query->chunkById(100, function ($reviews) use ($reviewReplyDraftService, &$considered, &$matched, &$regenerated, &$summary): void {
            foreach ($reviews as $review) {
                $considered++;

                if (! $this->matchesReviewTextFilter($review)) {
                    $this->recordSkip($summary, 'skipped', sprintf('Review %d skipped: review text filter', $review->id));

                    continue;
                }

                $draft = $review->replyDrafts->sortByDesc('id')->first();
                $skipReason = $this->skipReason($review, $draft, $reviewReplyDraftService);

                if ($skipReason !== null) {
                    $this->recordSkip($summary, $this->skipBucket($skipReason), sprintf('Review %d %s: %s', $review->id, $this->skipBucket($skipReason) === 'blocked' ? 'blocked' : 'skipped', $skipReason));

                    continue;
                }

                $matched++;
                $this->line(sprintf('Review %d selected: %s', $review->id, $draft === null ? 'missing eligible suggestion' : 'eligible existing suggestion'));

                if ($this->option('dry-run')) {
                    $this->printDryRunPreview($reviewReplyDraftService, $review, $draft, $summary);

                    continue;
                }

                $oldSource = $draft?->resolvedGenerationSource() ?? 'unknown';
                $options = $this->generationOptions(forceAi: true);
                $updatedDraft = $draft?->analysisResult !== null
                    ? $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($draft->analysisResult, true, $options)
                    : $reviewReplyDraftService->createDraftForReview($review, $options);

                if ($updatedDraft === null) {
                    $this->recordSkip($summary, 'skipped', sprintf('Review %d skipped: no safe suggestion created', $review->id));

                    continue;
                }

                $regenerated++;
                $result = $this->regenerationResult($updatedDraft);
                $summary[$result]++;
                $summary['unknown_source_cleaned'] += $oldSource === 'unknown' && $updatedDraft->resolvedGenerationSource() !== 'unknown' ? 1 : 0;
                $this->line(sprintf(
                    'Review %d %s: %s -> %s | %s -> %s',
                    $review->id,
                    $result,
                    $this->preview($draft?->draft_text ?? '[missing]'),
                    $this->preview($updatedDraft->draft_text),
                    $oldSource,
                    $updatedDraft->resolvedGenerationSource(),
                ));
                $this->batchDelay();
            }
        });

        $this->info("Reviews considered: {$considered}");
        $this->info("All eligible reviews matched: {$matched}");
        $this->info("Suggestions regenerated: {$regenerated}");
        $this->printSummary($summary);

        return self::SUCCESS;
    }

    private function overwriteAllLocal(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        if (! filled($this->option('tenant'))) {
            $this->error('--overwrite-all-local requires --tenant=TENANT_ID.');

            return self::INVALID;
        }

        if (! (bool) $this->option('force')) {
            $this->error('--overwrite-all-local requires --force.');

            return self::INVALID;
        }

        if (! (bool) $this->option('dry-run')) {
            $this->warn('DANGER: overwriting all local Greplio review reply suggestions for tenant '.(int) $this->option('tenant').'.');
            $this->warn('This command does not publish to Google and does not update any public Google reply.');
        }

        $this->line('Dry-run provider calls: '.((bool) $this->option('dry-run') ? 'no' : 'n/a'));
        $this->line('dry_run_provider_calls='.((bool) $this->option('dry-run') ? 'no' : 'n/a'));
        $this->line('Live provider calls: '.((bool) $this->option('no-provider') ? 'no (--no-provider)' : 'yes'));
        $this->line('google_api_calls: 0');

        $query = Review::query()
            ->with(['location', 'latestAnalysisResult', 'replyDrafts.events', 'replyDrafts.analysisResult'])
            ->where('tenant_id', (int) $this->option('tenant'))
            ->orderBy('id');

        // All rows are included by default, including Published.
        // --include-published is a no-op kept for backward compatibility.

        if ($this->locationOption() !== null) {
            $query->where('location_id', $this->locationOption());
        }

        if ($this->reviewOption() !== null) {
            $query->whereKey($this->reviewOption());
        }

        $summary = [
            'total_considered' => 0,
            'total_overwritten' => 0,
            'ai_saved' => 0,
            'fallback_saved' => 0,
            'blocked' => 0,
            'failed_true_safety_only' => 0,
            'google_api_calls' => 0,
        ];

        $query->chunkById(100, function ($reviews) use ($reviewReplyDraftService, &$summary): void {
            foreach ($reviews as $review) {
                $summary['total_considered']++;

                if (! $this->matchesReviewTextFilter($review)) {
                    $summary['blocked']++;
                    $this->line(sprintf('Review %d blocked: review text filter', $review->id));

                    continue;
                }

                $draft = $review->replyDrafts->sortByDesc('id')->first();
                $this->warnIfPublicReplyWouldRemainUnchanged($review, $draft);

                if ($this->option('dry-run')) {
                    $this->printOverwriteDryRunPreview($reviewReplyDraftService, $review, $draft, $summary);

                    continue;
                }

                $oldSource = $draft?->resolvedGenerationSource() ?? 'unknown';
                $options = $this->generationOptions(forceAi: true);
                $updatedDraft = $draft?->analysisResult !== null
                    ? $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($draft->analysisResult, true, $options)
                    : $reviewReplyDraftService->createDraftForReview($review, $options);

                if ($updatedDraft === null) {
                    $summary['blocked']++;
                    $this->line(sprintf('Review %d blocked: no safe local suggestion created', $review->id));

                    continue;
                }

                $summary['total_overwritten']++;
                $result = $this->regenerationResult($updatedDraft);

                if ($result === 'still_failed') {
                    $summary['failed_true_safety_only']++;
                } else {
                    $summary[$result]++;
                }

                $this->line(sprintf(
                    'Review %d overwritten: %s -> %s | %s -> %s | provider_attempted=%s | provider_succeeded=%s | fallback_reason=%s | old_status=%s',
                    $review->id,
                    $this->preview($draft?->draft_text ?? '[missing]'),
                    $this->preview($updatedDraft->draft_text),
                    $oldSource,
                    $updatedDraft->resolvedGenerationSource(),
                    $this->yesNo((bool) data_get($updatedDraft->metadata, 'provider_attempted', false)),
                    $this->yesNo((bool) data_get($updatedDraft->metadata, 'provider_succeeded', false)),
                    data_get($updatedDraft->metadata, 'fallback_reason') ?: 'none',
                    $draft?->status ?? '[missing]',
                ));
                $this->batchDelay();
            }
        });

        $this->printOverwriteSummary($summary);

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

        if ($this->locationOption() !== null) {
            $query->where('location_id', $this->locationOption());
        }

        if ($this->reviewOption() !== null) {
            $query->whereKey($this->reviewOption());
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

                if (! $this->matchesReviewTextFilter($review)) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped: review text filter', $review->id));

                    continue;
                }

                $matched++;
                $this->line(sprintf(
                    'Review %d selected: missing eligible reply draft%s',
                    $review->id,
                    $analysisResult === null ? ' with no analysis result' : ''
                ));

                if ($this->option('dry-run')) {
                    $this->printDryRunPreview($reviewReplyDraftService, $review, null);

                    continue;
                }

                $draft = $reviewReplyDraftService->createDraftForReview($review, $this->generationOptions(forceAi: true));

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
            ->orderBy('id');

        if (! (bool) $this->option('include-manual')) {
            $query->whereDoesntHave('events', function ($query): void {
                $query->where('event_type', ReviewReplyDraftEventType::DRAFT_EDITED);
            });
        }

        if (filled($this->option('tenant'))) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        if ($this->locationOption() !== null) {
            $query->where('location_id', $this->locationOption());
        }

        if (filled($this->option('failed-reason'))) {
            $query->where(function ($query): void {
                $query->where('metadata->failure_reason', (string) $this->option('failed-reason'))
                    ->orWhere('metadata->fallback_reason', (string) $this->option('failed-reason'));
            });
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

                if (! $this->matchesReviewTextFilter($review)) {
                    $skipped++;
                    $this->line(sprintf('Review %d skipped: review text filter', $review->id));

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
                    $this->printDryRunPreview($reviewReplyDraftService, $review, $draft);
                    $this->line(sprintf('Review %d skipped', $review->id));

                    continue;
                }

                if ($draft->analysisResult !== null) {
                    $updatedDraft = $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($draft->analysisResult, true, $this->generationOptions(forceAi: true));
                } else {
                    $updatedDraft = $reviewReplyDraftService->createDraftForReview($review, $this->generationOptions(forceAi: true));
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

    private function skipReason(Review $review, ?ReviewReplyDraft $draft, ReviewReplyDraftService $reviewReplyDraftService): ?string
    {
        if ($this->reviewHasOwnerAnswer($review)) {
            return 'already has a published Google owner reply';
        }

        if ($draft === null) {
            return null;
        }

        if ($draft->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            return 'suggestion already marked published';
        }

        if (in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)) {
            return 'draft is blocked';
        }

        if (! (bool) $this->option('include-manual') && $draft->events->contains(fn (ReviewReplyDraftEvent $event): bool => $event->event_type === ReviewReplyDraftEventType::DRAFT_EDITED)) {
            return 'manually edited';
        }

        if (! $this->matchesSourceFilter($draft)) {
            return 'source filter';
        }

        if ((bool) $this->option('only-fallback') && filled($this->option('failed-reason'))) {
            if (data_get($draft->metadata, 'fallback_reason') !== (string) $this->option('failed-reason')) {
                return 'fallback reason filter';
            }
        }

        if (((bool) $this->option('only-quality-issues') || (bool) $this->option('only-failing-quality')) && $reviewReplyDraftService->qualityEvaluationForDraft($draft)?->passed !== false) {
            return 'no quality issue';
        }

        if (! $this->optionImpliesRegeneration() && ! (bool) $this->option('force') && ! $this->draftIsFailedOrFallback($draft)) {
            return 'existing generated suggestion requires --force';
        }

        return null;
    }

    private function matchesSourceFilter(ReviewReplyDraft $draft): bool
    {
        $source = $draft->resolvedGenerationSource();

        if ((bool) $this->option('only-provider-disabled')) {
            return $source === 'fallback'
                && data_get($draft->metadata, 'fallback_reason') === 'provider_disabled';
        }

        if ((bool) $this->option('only-fallback')) {
            return $source === 'fallback';
        }

        if ((bool) $this->option('only-ai')) {
            return $source === 'ai';
        }

        if ((bool) $this->option('only-unknown')) {
            return $source === 'unknown';
        }

        return true;
    }

    private function draftIsFailedOrFallback(ReviewReplyDraft $draft): bool
    {
        return ($draft->metadata['ai_failed'] ?? false) === true
            || filled($draft->metadata['failure_reason'] ?? null)
            || $draft->publish_status === ReviewReplyPublishStatus::FAILED
            || $draft->resolvedGenerationSource() === 'fallback';
    }

    private function optionImpliesRegeneration(): bool
    {
        return (bool) $this->option('only-ready')
            || (bool) $this->option('only-fallback')
            || (bool) $this->option('only-provider-disabled')
            || (bool) $this->option('only-ai')
            || (bool) $this->option('only-unknown')
            || (bool) $this->option('only-quality-issues')
            || (bool) $this->option('only-failing-quality');
    }

    private function skipBucket(string $reason): string
    {
        return match ($reason) {
            'already has a published Google owner reply', 'suggestion already marked published' => 'google_published_skipped',
            'manually edited' => 'manual_skipped',
            'draft is blocked' => 'blocked',
            default => 'skipped',
        };
    }

    private function matchesReviewTextFilter(?Review $review): bool
    {
        if ($review === null) {
            return false;
        }

        $hasWrittenReview = filled(trim((string) ($review->review_text ?: $review->original_review_text)));

        if ((bool) $this->option('only-rating-only') && $hasWrittenReview) {
            return false;
        }

        if ((bool) $this->option('only-written') && ! $hasWrittenReview) {
            return false;
        }

        return true;
    }

    private function printDryRunPreview(ReviewReplyDraftService $reviewReplyDraftService, ?Review $review, ?ReviewReplyDraft $draft, ?array &$summary = null): void
    {
        if ($review === null) {
            return;
        }

        $preview = $reviewReplyDraftService->previewDraftForReview($review, $this->generationOptions(forceAi: false, dryRun: true));
        $oldSource = $draft?->resolvedGenerationSource() ?? 'unknown';
        $newSource = $this->option('dry-run') ? 'pending_live_generation' : (string) ($preview['generation_source'] ?? 'unknown');
        $result = $newSource === 'ai' ? 'ai_saved' : 'fallback_saved';

        if ($summary !== null) {
            if (! $this->option('dry-run')) {
                $summary[$result]++;
            }
            $summary['unknown_source_cleaned'] += $oldSource === 'unknown' && $newSource !== 'unknown' ? 1 : 0;
        }

        $this->line(sprintf(
            'Review %d dry-run: %s -> %s | %s -> %s | provider_attempted=%s | provider_succeeded=%s | fallback_reason=%s | %s',
            $review->id,
            $this->preview($draft?->draft_text ?? '[missing]'),
            $this->preview((string) $preview['draft_text']),
            $oldSource,
            $newSource,
            $this->yesNo((bool) ($preview['provider_attempted'] ?? false)),
            $this->yesNo((bool) ($preview['provider_succeeded'] ?? false)),
            $preview['fallback_reason'] ?: 'none',
            $result,
        ));
    }

    /**
     * @param  array<string, int>  $summary
     */
    private function printOverwriteDryRunPreview(ReviewReplyDraftService $reviewReplyDraftService, Review $review, ?ReviewReplyDraft $draft, array &$summary): void
    {
        $preview = $reviewReplyDraftService->previewDraftForReview($review, $this->generationOptions(forceAi: false, dryRun: true));
        $oldSource = $draft?->resolvedGenerationSource() ?? 'unknown';
        $newSource = 'pending_live_generation';

        $this->line(sprintf(
            'Review %d dry-run overwrite: %s -> %s | %s -> %s | provider_attempted=%s | provider_succeeded=%s | fallback_reason=%s',
            $review->id,
            $this->preview($draft?->draft_text ?? '[missing]'),
            $this->preview((string) $preview['draft_text']),
            $oldSource,
            $newSource,
            $this->yesNo((bool) ($preview['provider_attempted'] ?? false)),
            $this->yesNo((bool) ($preview['provider_succeeded'] ?? false)),
            $preview['fallback_reason'] ?: 'none',
        ));
        $this->line(sprintf(
            'Review %d old_status: %s',
            $review->id,
            $draft?->status ?? '[missing]',
        ));
        $this->line('would_overwrite: yes');
    }

    /**
     * @return array<string, bool>
     */
    private function generationOptions(bool $forceAi = false, bool $dryRun = false): array
    {
        return [
            'force' => true,
            'preserve_published_state' => true,
            'ai' => $forceAi && ! (bool) $this->option('no-provider') && ! $dryRun,
            'no_ai' => (bool) $this->option('no-provider') || $dryRun,
        ];
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    private function warnIfPublicReplyWouldRemainUnchanged(Review $review, ?ReviewReplyDraft $draft): void
    {
        if (
            $this->reviewHasOwnerAnswer($review)
            || $draft?->publish_status === ReviewReplyPublishStatus::PUBLISHED
            || $draft?->published_at !== null
            || filled($draft?->external_publish_reference)
        ) {
            $this->warn(sprintf('Review %d: Local record overwritten only; Google public reply was not changed.', $review->id));
        }
    }

    private function preview(?string $text): string
    {
        return Str::limit(Str::squish((string) $text), 120, '');
    }

    private function locationOption(): ?int
    {
        $value = $this->option('location') ?: $this->option('location-id');

        return filled($value) ? (int) $value : null;
    }

    private function reviewOption(): ?int
    {
        return filled($this->option('review')) ? (int) $this->option('review') : null;
    }

    /**
     * @return array<string, int>
     */
    private function emptySummary(): array
    {
        return [
            'ai_saved' => 0,
            'fallback_saved' => 0,
            'skipped' => 0,
            'blocked' => 0,
            'manual_skipped' => 0,
            'google_published_skipped' => 0,
            'unknown_source_cleaned' => 0,
        ];
    }

    /**
     * @param  array<string, int>  $summary
     */
    private function recordSkip(array &$summary, string $bucket, string $message): void
    {
        $summary[$bucket] = ($summary[$bucket] ?? 0) + 1;
        $this->line($message);
    }

    /**
     * @param  array<string, int>  $summary
     */
    private function printSummary(array $summary): void
    {
        foreach ($summary as $label => $count) {
            $this->info("{$label}: {$count}");
        }
    }

    private function printGenerationConfiguration(): void
    {
        $maxOutputTokens = config('services.greplio.openai_reply_max_output_tokens');

        $this->line('model: '.(string) config('services.greplio.openai_reply_model', config('services.greplio.greplio_openai_model')));
        $this->line('reasoning_effort: '.(string) config('services.greplio.openai_reply_reasoning_effort', 'low'));
        $this->line('max_output_tokens: '.json_encode(filled($maxOutputTokens) ? (int) $maxOutputTokens : null, JSON_THROW_ON_ERROR));
        $this->line('google_api_calls: 0');
    }

    /**
     * @param  array<string, int>  $summary
     */
    private function printOverwriteSummary(array $summary): void
    {
        foreach ([
            'total_considered',
            'total_overwritten',
            'ai_saved',
            'fallback_saved',
            'blocked',
            'failed_true_safety_only',
            'google_api_calls',
        ] as $label) {
            $this->info("{$label}: {$summary[$label]}");
        }
    }

    private function retryableFailureReason(string $reason): bool
    {
        return in_array($reason, ['openai_429_rate_limit', 'openai_429_unknown', 'openai_5xx', 'openai_timeout', 'openai_network_error'], true);
    }

    private function regenerationResult(ReviewReplyDraft $draft): string
    {
        if ($draft->publish_status === ReviewReplyPublishStatus::FAILED) {
            return 'still_failed';
        }

        if ($draft->resolvedGenerationSource() === 'fallback') {
            return 'fallback_saved';
        }

        if ($draft->resolvedGenerationSource() === 'ai' && filled($draft->draft_text)) {
            return 'ai_saved';
        }

        return filled($draft->draft_text) ? 'fallback_saved' : 'still_failed';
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
