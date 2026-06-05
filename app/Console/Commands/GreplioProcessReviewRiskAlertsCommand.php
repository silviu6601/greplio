<?php

namespace App\Console\Commands;

use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewRiskAlertService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:process-review-risk-alerts {--tenant-id=} {--location-id=} {--review-id=} {--force} {--dry-run}')]
#[Description('Create or update Greplio review risk alerts from review analysis results.')]
class GreplioProcessReviewRiskAlertsCommand extends Command
{
    public function handle(ReviewRiskAlertService $reviewRiskAlertService): int
    {
        $query = ReviewAnalysisResult::query()
            ->with(['review', 'tenant', 'location'])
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

        $processed = 0;
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $highRisk = 0;
        $criticalRisk = 0;

        $query->chunkById(250, function ($analysisResults) use (&$processed, &$created, &$updated, &$skipped, &$highRisk, &$criticalRisk, $reviewRiskAlertService): void {
            foreach ($analysisResults as $analysisResult) {
                if ($analysisResult->risk_level === 'high') {
                    $highRisk++;
                }

                if ($analysisResult->risk_level === 'critical') {
                    $criticalRisk++;
                }

                if (! $reviewRiskAlertService->shouldCreateAlert($analysisResult)) {
                    $skipped++;

                    continue;
                }

                if (! $this->option('force') && $this->hasResolvedAlert($analysisResult)) {
                    $skipped++;

                    continue;
                }

                if ($this->option('dry-run')) {
                    $processed++;

                    continue;
                }

                $result = $reviewRiskAlertService->process($analysisResult, (bool) $this->option('force'));
                $processed++;
                $created += $result['created'] ? 1 : 0;
                $updated += $result['updated'] ? 1 : 0;
                $skipped += $result['skipped'] ? 1 : 0;
            }
        });

        $this->info("Review risk analysis results processed: {$processed}");
        $this->info("Review risk alerts created: {$created}");
        $this->info("Review risk alerts updated: {$updated}");
        $this->info("Review risk analysis results skipped: {$skipped}");
        $this->info("High risk results seen: {$highRisk}");
        $this->info("Critical risk results seen: {$criticalRisk}");

        return self::SUCCESS;
    }

    private function hasResolvedAlert(ReviewAnalysisResult $analysisResult): bool
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', $analysisResult->tenant_id)
            ->where('review_id', $analysisResult->review_id)
            ->where('alert_key', 'analysis:'.$analysisResult->analysis_version)
            ->where('status', 'resolved')
            ->exists();
    }
}
