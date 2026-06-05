<?php

namespace App\Console\Commands;

use App\Models\Review;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:draft-review-replies {--tenant-id=} {--location-id=} {--review-id=} {--provider=} {--ai} {--no-ai} {--force} {--dry-run}')]
#[Description('Create or update safe review reply drafts.')]
class GreplioDraftReviewRepliesCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        $provider = filled($this->option('provider')) ? (string) $this->option('provider') : null;

        if ($provider !== null && ! in_array($provider, ['rule_based', 'openai'], true)) {
            $this->error('The --provider option must be rule_based or openai.');

            return self::INVALID;
        }

        $query = Review::query()
            ->with(['latestAnalysisResult', 'tenant'])
            ->whereHas('latestAnalysisResult', function ($query): void {
                $query->where('reply_needed', true);
            })
            ->orderBy('id');

        if (filled($this->option('tenant-id'))) {
            $query->where('tenant_id', (int) $this->option('tenant-id'));
        }

        if (filled($this->option('location-id'))) {
            $query->where('location_id', (int) $this->option('location-id'));
        }

        if (filled($this->option('review-id'))) {
            $query->whereKey((int) $this->option('review-id'));
        }

        $reviewed = 0;
        $drafted = 0;
        $skipped = 0;
        $requiresApproval = 0;
        $highRisk = 0;

        $query->chunkById(250, function ($reviews) use (&$reviewed, &$drafted, &$skipped, &$requiresApproval, &$highRisk, $reviewReplyDraftService): void {
            foreach ($reviews as $review) {
                $reviewed++;
                $analysisResult = $review->latestAnalysisResult;

                if (in_array($analysisResult?->risk_level, ['high', 'critical'], true)) {
                    $highRisk++;
                }

                if ($this->reviewHasOwnerAnswer($review) && ! $this->option('force')) {
                    $skipped++;

                    continue;
                }

                if ($this->option('dry-run')) {
                    $drafted++;

                    if ($analysisResult !== null && ($analysisResult->reply_needed || in_array($analysisResult->risk_level, ['medium', 'high', 'critical'], true))) {
                        $requiresApproval++;
                    }

                    continue;
                }

                $draft = $analysisResult === null
                    ? $reviewReplyDraftService->createDraftForReview($review, array_merge(['force' => (bool) $this->option('force')], $this->generationOptions()))
                    : $reviewReplyDraftService->createOrUpdateDraftFromAnalysis($analysisResult, (bool) $this->option('force'), $this->generationOptions());

                if ($draft === null) {
                    $skipped++;

                    continue;
                }

                $drafted++;
                $requiresApproval += $draft->requires_approval ? 1 : 0;
            }
        });

        $this->info("Reviews considered: {$reviewed}");
        $this->info("Reply drafts created or updated: {$drafted}");
        $this->info("Reviews skipped: {$skipped}");
        $this->info("Drafts requiring approval: {$requiresApproval}");
        $this->info("High risk reviews seen: {$highRisk}");

        return self::SUCCESS;
    }

    private function reviewHasOwnerAnswer(Review $review): bool
    {
        return $review->has_owner_answer
            || $review->is_answered
            || filled($review->owner_answer)
            || filled($review->owner_reply_text);
    }

    /**
     * @return array<string, mixed>
     */
    private function generationOptions(): array
    {
        $options = [
            'ai' => (bool) $this->option('ai'),
            'no_ai' => (bool) $this->option('no-ai'),
        ];

        if (filled($this->option('provider'))) {
            $options['provider'] = (string) $this->option('provider');
        }

        return $options;
    }
}
