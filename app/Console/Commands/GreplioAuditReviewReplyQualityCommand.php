<?php

namespace App\Console\Commands;

use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:audit-review-reply-quality {--tenant=} {--limit=} {--json}')]
#[Description('Audit AI review reply draft quality without modifying any data.')]
class GreplioAuditReviewReplyQualityCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        if (! filled($this->option('tenant'))) {
            $this->error('The --tenant option is required.');

            return self::INVALID;
        }

        $limit = filled($this->option('limit')) ? max(1, (int) $this->option('limit')) : null;
        $query = ReviewReplyDraft::query()
            ->with(['review.location', 'analysisResult'])
            ->where('tenant_id', (int) $this->option('tenant'))
            ->orderByDesc('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $drafts = $query->get();
        $reasonCounts = [];
        $examples = [];
        $passed = 0;
        $failed = 0;
        $scoreTotal = 0;

        foreach ($drafts as $draft) {
            $evaluation = $reviewReplyDraftService->qualityEvaluationForDraft($draft);

            if ($evaluation === null) {
                continue;
            }

            $scoreTotal += $evaluation->score;

            if ($evaluation->passed) {
                $passed++;
            } else {
                $failed++;

                foreach ($evaluation->reasons as $reason) {
                    $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + 1;
                }

                if (count($examples) < 5) {
                    $examples[] = [
                        'review_id' => $draft->review_id,
                        'location' => $draft->review?->location?->name,
                        'rating' => $draft->review?->rating,
                        'review_language' => $draft->review?->original_language ?? $draft->analysisResult?->detected_language,
                        'reply_language' => $evaluation->languageDetected,
                        'current_reply' => Str::limit((string) $draft->draft_text, 240),
                        'score' => $evaluation->score,
                        'reasons' => $evaluation->reasons,
                    ];
                }
            }
        }

        arsort($reasonCounts);

        $report = [
            'total_checked' => $passed + $failed,
            'passed' => $passed,
            'failed' => $failed,
            'average_score' => ($passed + $failed) > 0 ? (int) round($scoreTotal / ($passed + $failed)) : 0,
            'common_reasons' => $reasonCounts,
            'examples' => $examples,
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('Total checked: '.$report['total_checked']);
        $this->info('Passed: '.$report['passed']);
        $this->info('Failed: '.$report['failed']);
        $this->info('Average score: '.$report['average_score']);
        $this->line('Common reasons: '.($reasonCounts === [] ? 'none' : json_encode($reasonCounts, JSON_THROW_ON_ERROR)));

        foreach ($examples as $example) {
            $this->line(sprintf(
                'Review %d | %s | rating %s | review %s | reply %s | score %d | reasons: %s | reply: %s',
                $example['review_id'],
                $example['location'] ?? 'Unknown location',
                $example['rating'] ?? 'n/a',
                $example['review_language'] ?? 'unknown',
                $example['reply_language'] ?? 'unknown',
                $example['score'],
                implode(',', $example['reasons']),
                $example['current_reply'],
            ));
        }

        return self::SUCCESS;
    }
}
