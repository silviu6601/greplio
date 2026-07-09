<?php

namespace App\Console\Commands;

use App\Constants\GoogleReviewReportCategory;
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
        $cleanupCounts = [
            'invalid_categories_cleaned' => 0,
            'internal_evidence_cleaned' => 0,
            'possibly_reportable_downgraded_without_category' => 0,
        ];

        $query->chunkById(100, function ($reviews) use (&$checked, &$written, &$cleanupCounts, $reportabilityService): void {
            foreach ($reviews as $review) {
                $checked++;
                $existing = ReviewReportabilityAnalysis::query()
                    ->where('review_id', $review->id)
                    ->where('analysis_version', 'v1')
                    ->first();
                $oldStatus = $existing?->status ?? 'none';
                $oldCategory = $existing?->recommended_policy_category ?: 'none';

                if ((bool) $this->option('dry-run')) {
                    $analysis = $reportabilityService->previewReviewAnalysis($review);
                    $this->countCleanup($cleanupCounts, $existing, $analysis);

                    $this->writeAnalysisLine($review->id, $oldStatus, $oldCategory, $analysis);

                    continue;
                }

                $analysis = $reportabilityService->analyzeReview($review, (bool) $this->option('force') || filled($this->option('review')));
                $written++;
                $this->countCleanup($cleanupCounts, $existing, $analysis->toArray());

                $this->writeAnalysisLine($review->id, $oldStatus, $oldCategory, $analysis->toArray());
            }
        });

        $this->line('total_checked: '.$checked);
        $this->line('total_written: '.$written);
        $this->line('manual_status_preserved: yes');
        $this->line('insufficient_evidence_status_supported: '.(array_key_exists(ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE, ReviewReportabilityStatus::options()) ? 'yes' : 'no'));
        $this->line('invalid_categories_cleaned: '.$cleanupCounts['invalid_categories_cleaned']);
        $this->line('internal_evidence_cleaned: '.$cleanupCounts['internal_evidence_cleaned']);
        $this->line('possibly_reportable_downgraded_without_category: '.$cleanupCounts['possibly_reportable_downgraded_without_category']);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $analysis
     */
    private function writeAnalysisLine(int $reviewId, string $oldStatus, string $oldCategory, array $analysis): void
    {
        $status = (string) ($analysis['status'] ?? 'none');
        $category = (string) (GoogleReviewReportCategory::validValue($analysis['recommended_policy_category'] ?? null) ?: 'none');
        $confidence = (int) ($analysis['confidence_score'] ?? 0);
        $evidence = implode(' | ', (array) ($analysis['evidence_snippets'] ?? ['No clear Google policy evidence found.']));
        $whyNot = (string) data_get($analysis, 'metadata.why_not', '-');
        $policy = (string) ($analysis['policy_source_version'] ?? data_get($analysis, 'metadata.policy_source_version', '-'));
        $policyStatus = (string) ($analysis['policy_source_status'] ?? data_get($analysis, 'metadata.policy_source_status', '-'));

        $this->line("review_id: {$reviewId} {$oldStatus} -> {$status} category: {$oldCategory} -> {$category} confidence: {$confidence} evidence: {$evidence} why_not: {$whyNot} policy: {$policy} source_status: {$policyStatus}");
    }

    /**
     * @param  array{invalid_categories_cleaned: int, internal_evidence_cleaned: int, possibly_reportable_downgraded_without_category: int}  $cleanupCounts
     * @param  array<string, mixed>  $analysis
     */
    private function countCleanup(array &$cleanupCounts, ?ReviewReportabilityAnalysis $existing, array $analysis): void
    {
        if ($existing === null) {
            return;
        }

        $oldCategory = $existing->recommended_policy_category;
        $newCategory = GoogleReviewReportCategory::validValue($analysis['recommended_policy_category'] ?? null);
        $oldInvalidCategory = filled($oldCategory) && ! GoogleReviewReportCategory::isValid($oldCategory);

        if ($oldInvalidCategory && $newCategory !== $oldCategory) {
            $cleanupCounts['invalid_categories_cleaned']++;
        }

        $oldInternalEvidence = collect($existing->evidence_snippets ?? [])
            ->contains(fn (mixed $snippet): bool => is_scalar($snippet) && ReviewReportabilityAnalysis::isInternalEvidenceSnippet((string) $snippet));
        $newInternalEvidence = collect((array) ($analysis['evidence_snippets'] ?? []))
            ->contains(fn (mixed $snippet): bool => is_scalar($snippet) && ReviewReportabilityAnalysis::isInternalEvidenceSnippet((string) $snippet));

        if ($oldInternalEvidence && ! $newInternalEvidence) {
            $cleanupCounts['internal_evidence_cleaned']++;
        }

        $newStatus = (string) ($analysis['status'] ?? '');

        if ($existing->status === ReviewReportabilityStatus::POSSIBLY_REPORTABLE
            && ($oldCategory === null || $oldInvalidCategory)
            && ! in_array($newStatus, [ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::LIKELY_REPORTABLE], true)) {
            $cleanupCounts['possibly_reportable_downgraded_without_category']++;
        }
    }
}
