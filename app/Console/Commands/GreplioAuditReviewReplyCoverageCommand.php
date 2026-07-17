<?php

namespace App\Console\Commands;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:audit-review-reply-coverage {--tenant=} {--json}')]
#[Description('Audit tenant review reply draft coverage without modifying data.')]
class GreplioAuditReviewReplyCoverageCommand extends Command
{
    public function handle(): int
    {
        if (! filled($this->option('tenant'))) {
            $this->error('The --tenant option is required.');

            return self::INVALID;
        }

        $counts = [
            'total_reviews' => 0,
            'already_answered_published' => 0,
            'ready_suggestions' => 0,
            'missing_suggestions' => 0,
            'blocked_skipped' => 0,
            'generation_failures' => 0,
        ];
        $failuresByReason = [];
        $examples = [];

        Review::query()
            ->with(['location', 'latestAnalysisResult', 'replyDrafts.events'])
            ->where('tenant_id', (int) $this->option('tenant'))
            ->orderBy('id')
            ->chunkById(100, function ($reviews) use (&$counts, &$failuresByReason, &$examples): void {
                foreach ($reviews as $review) {
                    $counts['total_reviews']++;
                    $draft = $review->replyDrafts->sortByDesc('id')->first();
                    $classification = $this->classify($review, $draft);
                    $counts[$classification['bucket']]++;

                    if ($classification['bucket'] === 'generation_failures') {
                        $reason = $classification['reason'];
                        $failuresByReason[$reason] ??= [
                            'count' => 0,
                            'retryable' => $this->retryableFailureReason($reason),
                        ];
                        $failuresByReason[$reason]['count']++;
                    }

                    if (in_array($classification['bucket'], ['missing_suggestions', 'blocked_skipped', 'generation_failures'], true) && count($examples) < 10) {
                        $examples[] = [
                            'review_id' => $review->id,
                            'location' => $review->location?->name,
                            'rating' => $review->rating,
                            'review_text_preview' => Str::limit(trim((string) ($review->review_text ?: $review->original_review_text ?: '')), 120),
                            'reason' => $classification['reason'],
                        ];
                    }
                }
            });

        ksort($failuresByReason);

        $report = $counts + [
            'failures_by_reason' => $failuresByReason,
            'suggested_next_command' => $this->suggestedNextCommand($failuresByReason),
            'examples' => $examples,
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        foreach ($counts as $label => $count) {
            $this->info(str_replace('_', ' ', Str::headline($label)).': '.$count);
        }

        if ($failuresByReason !== []) {
            $this->info('Failures By Reason:');

            foreach ($failuresByReason as $reason => $details) {
                $this->line(sprintf(
                    '- %s: %d (%s)',
                    $reason,
                    $details['count'],
                    $details['retryable'] ? 'retryable' : 'non-retryable',
                ));
            }

            $suggestedCommand = $this->suggestedNextCommand($failuresByReason);

            if ($suggestedCommand !== null) {
                $this->info('Suggested next command:');
                $this->line($suggestedCommand);
            }
        }

        foreach ($examples as $example) {
            $this->line(sprintf(
                'Review %d | %s | rating %s | %s | reason: %s',
                $example['review_id'],
                $example['location'] ?? 'Unknown location',
                $example['rating'] ?? 'n/a',
                $example['review_text_preview'] !== '' ? $example['review_text_preview'] : '[rating only]',
                $example['reason'],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return array{bucket: string, reason: string}
     */
    private function classify(Review $review, ?ReviewReplyDraft $draft): array
    {
        $hasOwnerReply = $this->reviewHasOwnerAnswer($review);
        $isMarkedPublished = $draft?->publish_status === ReviewReplyPublishStatus::PUBLISHED;

        // Published rows should still have Greplio suggested replies.
        // Classify them as ready_suggestions or missing_suggestions, not already_answered_published.
        if ($hasOwnerReply || $isMarkedPublished) {
            if ($draft !== null && filled($draft->draft_text)) {
                return ['bucket' => 'ready_suggestions', 'reason' => 'published with local Greplio suggestion'];
            }

            return ['bucket' => 'missing_suggestions', 'reason' => 'published but missing local Greplio suggestion'];
        }

        if ($draft === null) {
            if ($review->latestAnalysisResult !== null && ! $review->latestAnalysisResult->reply_needed) {
                return ['bucket' => 'blocked_skipped', 'reason' => 'analysis says no reply needed'];
            }

            return ['bucket' => 'missing_suggestions', 'reason' => 'unanswered review has no reply draft'];
        }

        if (
            $draft->publish_status === ReviewReplyPublishStatus::FAILED
            || (! filled($draft->draft_text) && (($draft->metadata['ai_failed'] ?? false) === true || filled($draft->metadata['failure_reason'] ?? null)))
        ) {
            return ['bucket' => 'generation_failures', 'reason' => (string) ($draft->metadata['failure_reason'] ?? $draft->publish_blocked_reason ?? 'generation failed or fell back')];
        }

        if (
            in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)
            || $draft->publish_status === ReviewReplyPublishStatus::PUBLISH_BLOCKED
            || $draft->events->contains(fn ($event): bool => $event->event_type === ReviewReplyDraftEventType::DRAFT_EDITED)
        ) {
            return ['bucket' => 'blocked_skipped', 'reason' => $draft->publish_blocked_reason ?: 'draft is rejected, archived, blocked, or manually edited'];
        }

        if (filled($draft->draft_text)) {
            return ['bucket' => 'ready_suggestions', 'reason' => 'reply draft is present'];
        }

        return ['bucket' => 'missing_suggestions', 'reason' => 'reply draft exists but draft text is blank'];
    }

    private function reviewHasOwnerAnswer(Review $review): bool
    {
        return $review->has_owner_answer
            || $review->is_answered
            || filled($review->owner_answer)
            || filled($review->owner_reply_text);
    }

    /**
     * @param  array<string, array{count: int, retryable: bool}>  $failuresByReason
     */
    private function suggestedNextCommand(array $failuresByReason): ?string
    {
        if ($failuresByReason === []) {
            return null;
        }

        $tenant = (int) $this->option('tenant');

        foreach (['openai_429_rate_limit', 'openai_429_unknown', 'openai_5xx', 'openai_timeout', 'openai_network_error'] as $reason) {
            if (isset($failuresByReason[$reason])) {
                return "php artisan greplio:regenerate-review-replies --tenant={$tenant} --only-failed --failed-reason={$reason} --dry-run";
            }
        }

        return "php artisan greplio:regenerate-review-replies --tenant={$tenant} --only-failed --dry-run";
    }

    private function retryableFailureReason(string $reason): bool
    {
        return in_array($reason, ['openai_429_rate_limit', 'openai_429_unknown', 'openai_5xx', 'openai_timeout', 'openai_network_error'], true);
    }
}
