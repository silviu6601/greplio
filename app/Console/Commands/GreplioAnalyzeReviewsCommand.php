<?php

namespace App\Console\Commands;

use App\Models\ReviewAnalysisResult;
use App\Models\ReviewAnalysisSource;
use App\Services\Greplio\ReviewIntelligenceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:analyze-reviews {--tenant-id=} {--location-id=} {--review-id=} {--force} {--dry-run}')]
#[Description('Analyze Greplio review analysis sources without printing raw provider payloads.')]
class GreplioAnalyzeReviewsCommand extends Command
{
    public function handle(ReviewIntelligenceService $reviewIntelligenceService): int
    {
        $query = ReviewAnalysisSource::query()
            ->with(['review', 'tenant'])
            ->orderBy('id');

        if (filled($this->option('tenant-id'))) {
            $query->where('tenant_id', (int) $this->option('tenant-id'));
        }

        if (filled($this->option('location-id'))) {
            $query->where('location_id', (int) $this->option('location-id'));
        }

        if (filled($this->option('review-id'))) {
            $query->where('review_id', (int) $this->option('review-id'));
        }

        $analyzed = 0;
        $skipped = 0;
        $highRisk = 0;
        $replyNeeded = 0;

        $query->chunkById(250, function ($analysisSources) use (&$analyzed, &$skipped, &$highRisk, &$replyNeeded, $reviewIntelligenceService): void {
            foreach ($analysisSources as $analysisSource) {
                $alreadyAnalyzed = ReviewAnalysisResult::query()
                    ->where('review_id', $analysisSource->review_id)
                    ->where('analysis_version', 'v1')
                    ->exists();

                if ($alreadyAnalyzed && ! $this->option('force')) {
                    $skipped++;

                    continue;
                }

                if ($this->option('dry-run')) {
                    $analyzed++;

                    continue;
                }

                $result = $reviewIntelligenceService->analyze($analysisSource);
                $analyzed++;

                if (in_array($result->risk_level, ['high', 'critical'], true)) {
                    $highRisk++;
                }

                if ($result->reply_needed) {
                    $replyNeeded++;
                }
            }
        });

        $this->info("Review analysis sources analyzed: {$analyzed}");
        $this->info("Review analysis sources skipped: {$skipped}");
        $this->info("High risk results: {$highRisk}");
        $this->info("Reply needed results: {$replyNeeded}");

        return self::SUCCESS;
    }
}
