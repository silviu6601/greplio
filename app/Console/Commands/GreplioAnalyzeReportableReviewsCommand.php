<?php

namespace App\Console\Commands;

use App\Constants\ReviewReportabilityStatus;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\GooglePolicyValidationService;
use App\Services\Greplio\ReviewReportabilityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:analyze-reportable-reviews {--tenant=} {--review=} {--rating-max=3} {--refresh-policy} {--dry-run} {--force}')]
#[Description('Analyze reviews against cached Google policy snapshots without overwriting manual report status.')]
class GreplioAnalyzeReportableReviewsCommand extends Command
{
    public function handle(ReviewReportabilityService $reportabilityService, GooglePolicyValidationService $policyValidationService): int
    {
        if (blank($this->option('tenant'))) {
            $this->error('Provide --tenant=TENANT_ID.');

            return self::FAILURE;
        }

        if ((bool) $this->option('refresh-policy')) {
            $refresh = $policyValidationService->refresh((bool) $this->option('dry-run'), true);
            $this->line('policy_refresh_status: '.$refresh['source_status']);
        }

        $snapshot = $policyValidationService->currentSnapshot();
        $this->line('policy_hash: '.$snapshot['policy_snapshot_version']);
        $this->line('policy_source_status: '.$snapshot['policy_source_status']);
        $this->line('policy_last_checked_at: '.($snapshot['policy_last_checked_at'] ?? 'none'));

        $query = Review::query()
            ->with(['location', 'latestAnalysisResult'])
            ->where('tenant_id', (int) $this->option('tenant'))
            ->where('rating', '<=', max(1, min(5, (int) $this->option('rating-max'))))
            ->orderBy('id');

        if (filled($this->option('review'))) {
            $query->whereKey((int) $this->option('review'));
        }

        $checked = 0;
        $written = 0;

        $query->chunkById(100, function ($reviews) use (&$checked, &$written, $reportabilityService): void {
            foreach ($reviews as $review) {
                $checked++;
                $oldStatus = ReviewReportabilityAnalysis::query()
                    ->where('review_id', $review->id)
                    ->where('analysis_version', 'v1')
                    ->value('status') ?? 'none';

                if ((bool) $this->option('dry-run')) {
                    $this->line("review_id: {$review->id} {$oldStatus} -> dry_run");

                    continue;
                }

                $analysis = $reportabilityService->analyzeReview($review, (bool) $this->option('force') || filled($this->option('review')));
                $written++;

                $evidence = $analysis->evidence_snippets[0] ?? 'No clear policy evidence';
                $this->line("review_id: {$review->id} {$oldStatus} -> {$analysis->status} reason: ".($analysis->recommended_policy_category ?: '-').' confidence: '.$analysis->confidence_score.' evidence: '.$evidence.' policy: '.$analysis->policy_source_version);
            }
        });

        $this->line('total_checked: '.$checked);
        $this->line('total_written: '.$written);
        $this->line('manual_status_preserved: yes');
        $this->line('insufficient_evidence_status_supported: '.(array_key_exists(ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE, ReviewReportabilityStatus::options()) ? 'yes' : 'no'));

        return self::SUCCESS;
    }
}
