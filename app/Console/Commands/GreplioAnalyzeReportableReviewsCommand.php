<?php

namespace App\Console\Commands;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\GooglePolicyValidationService;
use App\Services\Greplio\ReviewReportability\GoogleReviewCategoryGate;
use App\Services\Greplio\ReviewReportabilityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:analyze-reportable-reviews {--tenant=} {--review=} {--all} {--rating-threshold=} {--rating-max=} {--only-unreviewed} {--refresh-policy} {--dry-run} {--force} {--limit=}')]
#[Description('Safely analyze tenant reviews against current Google report categories; never reports, edits reviews, or posts replies. Use --dry-run to simulate without DB writes or AI API calls.')]
class GreplioAnalyzeReportableReviewsCommand extends Command
{
    public function handle(ReviewReportabilityService $service, GooglePolicyValidationService $policyService, GoogleReviewCategoryGate $categoryGate): int
    {
        $tenantId = (int) $this->option('tenant');
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force') || (bool) $this->option('all') || filled($this->option('review'));

        if ($tenantId < 1) {
            $this->error('Provide --tenant=TENANT_ID.');

            return self::FAILURE;
        }

        // AI model validation before API calls
        $aiEnabled = (bool) config('services.greplio.review_reportability_ai_enabled', false);
        if ($aiEnabled && ! $dryRun) {
            $model = config('services.greplio.review_reportability_model');
            if (blank($model)) {
                $this->error('AI is enabled for reportable reviews but no model is configured (GREPLIO_OPENAI_REPORTABILITY_MODEL).');

                return self::FAILURE;
            }
            $apiKey = config('services.greplio.openai_api_key', config('services.openai.api_key'));
            if (blank($apiKey)) {
                $this->error('AI is enabled for reportable reviews but no API key is configured.');

                return self::FAILURE;
            }
        }

        if ((bool) $this->option('refresh-policy')) {
            $refresh = $policyService->refresh($dryRun, true);
            $this->line('policy_refresh_status: '.$refresh['source_status']);
        }

        $snapshot = $policyService->currentSnapshot();
        $counts = $this->emptySummary();
        $models = [];
        $efforts = [];
        $maxTokens = [];

        $query = Review::query()
            ->with(['tenant', 'location', 'latestAnalysisResult', 'latestReportabilityAnalysis'])
            ->where('tenant_id', $tenantId)
            ->when(filled($this->option('review')), fn ($query) => $query->whereKey((int) $this->option('review')))
            ->orderBy('id');

        // Pre-run count estimate
        $estimatedRowCount = $this->estimateRowCount($tenantId, filled($this->option('review')) ? (int) $this->option('review') : null);
        $this->line('estimated_review_count: '.$estimatedRowCount);
        if ($limit !== null) {
            $this->line('limit: '.$limit);
        }
        $this->line('');

        $query->chunkById(100, function ($reviews) use ($service, $categoryGate, &$counts, &$models, &$efforts, &$maxTokens, $dryRun, $force, $limit): void {
            foreach ($reviews as $review) {
                if ($limit !== null && $counts['total_analyzed'] >= $limit) {
                    continue;
                }
                $existing = $review->latestReportabilityAnalysis;
                $thresholdOption = $this->option('rating-threshold') ?? $this->option('rating-max');
                $threshold = filled($thresholdOption)
                    ? max(1, min(5, (int) $thresholdOption))
                    : $service->approvalThresholdForReview($review);
                $existingSignal = $existing !== null && (
                    $existing->validGoogleReportCategory() !== null
                    || in_array($existing->status, [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW], true)
                );

                if (! (bool) $this->option('all') && ! $service->shouldAnalyzeByDefault($review, $threshold) && ! $existingSignal) {
                    continue;
                }

                if ((bool) $this->option('only-unreviewed') && $existing !== null && $existing->status !== ReviewReportabilityStatus::NOT_CHECKED) {
                    continue;
                }

                $counts['total_considered']++;

                $beforeInvalid = $existing !== null
                    && filled($existing->recommended_policy_category)
                    && ! GoogleReviewReportCategory::isValid($existing->recommended_policy_category);
                $beforeInternalEvidence = $existing !== null && collect($existing->evidence_snippets ?? [])
                    ->contains(fn (mixed $snippet): bool => is_scalar($snippet) && ReviewReportabilityAnalysis::isInternalEvidenceSnippet((string) $snippet));
                $oldStatus = $existing?->status ?? 'none';
                $oldCategory = $existing?->recommended_policy_category ?: 'none';

                if ($dryRun) {
                    $result = $service->previewReviewAnalysis($review);
                    $counts['total_dry_run']++;
                } else {
                    $analysis = $service->analyzeReview($review, $force);

                    if ($beforeInvalid) {
                        $analysis->update(['metadata' => array_merge($analysis->metadata ?? [], ['invalid_category_normalized' => true])]);
                    }

                    $result = $analysis->refresh()->toArray();
                    $counts['total_analyzed']++;
                }

                $status = (string) ($result['status'] ?? ReviewReportabilityStatus::NOT_CHECKED);
                $category = GoogleReviewReportCategory::validValue($result['recommended_policy_category'] ?? null);
                $counts[$this->summaryStatusKey($status)]++;
                $counts['no_matching_category_count'] += $category === null ? 1 : 0;
                $counts['invalid_category_normalized'] += $beforeInvalid ? 1 : 0;
                $counts['internal_evidence_cleaned'] += $beforeInternalEvidence
                    && ! collect((array) ($result['evidence_snippets'] ?? []))->contains(fn (mixed $snippet): bool => is_scalar($snippet) && ReviewReportabilityAnalysis::isInternalEvidenceSnippet((string) $snippet)) ? 1 : 0;
                $counts['reportable_downgraded_without_category'] += in_array($oldStatus, [ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::LIKELY_REPORTABLE], true)
                    && $category === null
                    && ! in_array($status, [ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::LIKELY_REPORTABLE], true) ? 1 : 0;

                $metadata = (array) ($result['metadata'] ?? []);
                $analysisSource = $metadata['provider_used'] ?? ($dryRun ? 'dry_run_simulated' : 'unknown');
                $analysisModel = $metadata['model'] ?? config('services.greplio.review_reportability_model', 'none');
                $fallbackUsed = (bool) ($metadata['fallback_used'] ?? false);
                $fallbackReason = $metadata['safe_failure_reason'] ?? null;

                $this->line("review_id: {$review->id} analysis_source: {$analysisSource} model: {$analysisModel} fallback_used: ".($fallbackUsed ? 'yes' : 'no').($fallbackReason !== null ? " fallback_reason: {$fallbackReason}" : ''));
                $this->line("  {$oldStatus} -> {$status} category: {$oldCategory} -> ".($category ?? 'none'));
                $reviewText = (string) ($review->review_text ?: $review->original_review_text);
                $gateRejected = (bool) ($metadata['category_gate_rejected'] ?? false);
                $auditCategory = $category ?? GoogleReviewReportCategory::validValue($metadata['rejected_category'] ?? null);
                $gateAudit = $categoryGate->evaluate($auditCategory, $reviewText);
                $isReportable = in_array($status, [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE], true);
                $isRatingOnly = blank($review->review_text) && blank($review->original_review_text);
                $counts['category_gate_rejected'] += $gateRejected ? 1 : 0;
                $counts['personal_information_without_private_data'] += $auditCategory === GoogleReviewReportCategory::PERSONAL_INFORMATION && ! $gateAudit['passed'] ? 1 : 0;
                $counts['low_quality_customer_experience'] += $auditCategory === GoogleReviewReportCategory::LOW_QUALITY_INFORMATION && ! $gateAudit['passed'] ? 1 : 0;
                $counts['valid_category_gate_failed'] += $category !== null && ! $gateAudit['passed'] ? 1 : 0;
                $counts['report_note_after_gate_rejection'] += $gateRejected && filled($result['suggested_report_note'] ?? null) ? 1 : 0;
                $counts['reportable_without_valid_category'] += $isReportable && $category === null ? 1 : 0;
                $counts['report_note_without_valid_category'] += filled($result['suggested_report_note'] ?? null) && $category === null ? 1 : 0;
                $counts['customer_dispute_marked_reportable'] += $isReportable && $service->isCustomerDispute($review) && ($category === null || ! $gateAudit['passed']) ? 1 : 0;
                $counts['rating_only_marked_reportable'] += $isReportable && $isRatingOnly ? 1 : 0;
                $counts['not_helpful_rating_only'] += $isRatingOnly && $auditCategory === GoogleReviewReportCategory::NOT_HELPFUL ? 1 : 0;
                $counts['personal_information_financial_complaint'] += $auditCategory === GoogleReviewReportCategory::PERSONAL_INFORMATION && ! $gateAudit['passed'] ? 1 : 0;
                $models[] = (string) $analysisModel;
                $efforts[] = (string) ($metadata['reasoning_effort'] ?? config('services.greplio.review_reportability_reasoning_effort') ?: 'low');
                $maxTokens[] = $metadata['max_output_tokens'] ?? config('services.greplio.review_reportability_max_output_tokens');
            }
        });

        $this->line('total_considered: '.$counts['total_considered']);
        $this->line('total_analyzed: '.$counts['total_analyzed']);
        if ($dryRun) {
            $this->line('total_dry_run: '.($counts['total_dry_run'] ?? 0));
            $this->line('dry_run_note: No database writes or AI API calls were made');
        }
        $this->line('total_checked: '.$counts['total_considered']);
        $this->line('total_written: '.$counts['total_analyzed']);
        foreach (['likely_reportable', 'possibly_reportable', 'human_review', 'not_reportable', 'needs_review', 'invalid_category_normalized', 'no_matching_category_count'] as $key) {
            $this->line($key.': '.$counts[$key]);
        }
        $this->line('policy_cache_status: '.$snapshot['policy_source_status']);
        $this->line('policy_hash: '.$snapshot['policy_snapshot_version']);
        $this->line('ai_enabled_resolved: '.((bool) config('services.greplio.review_reportability_ai_enabled', false) ? 'true' : 'false'));
        $this->line('ai_model: '.$this->observedValue($models, (string) config('services.greplio.review_reportability_model')));
        $this->line('ai_reasoning_effort: '.$this->observedValue($efforts, (string) config('services.greplio.review_reportability_reasoning_effort') ?: 'low'));
        $this->line('ai_max_output_tokens: '.$this->observedValue($maxTokens, 'null'));
        $this->line('external_google_report_calls: 0');
        $this->line('manual_status_preserved: yes');
        $this->line('invalid_categories_cleaned: '.$counts['invalid_category_normalized']);
        $this->line('internal_evidence_cleaned: '.$counts['internal_evidence_cleaned']);
        $this->line('possibly_reportable_downgraded_without_category: '.$counts['reportable_downgraded_without_category']);
        foreach (['category_gate_rejected', 'personal_information_without_private_data', 'low_quality_customer_experience', 'valid_category_gate_failed', 'report_note_after_gate_rejection', 'reportable_without_valid_category', 'report_note_without_valid_category', 'customer_dispute_marked_reportable', 'rating_only_marked_reportable', 'not_helpful_rating_only', 'personal_information_financial_complaint'] as $key) {
            $this->line($key.': '.$counts[$key]);
        }

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    private function emptySummary(): array
    {
        return array_fill_keys([
            'total_considered', 'total_analyzed', 'total_dry_run', 'likely_reportable', 'possibly_reportable', 'human_review',
            'not_reportable', 'needs_review', 'invalid_category_normalized', 'no_matching_category_count',
            'internal_evidence_cleaned', 'reportable_downgraded_without_category',
            'category_gate_rejected', 'personal_information_without_private_data', 'low_quality_customer_experience',
            'valid_category_gate_failed', 'report_note_after_gate_rejection', 'reportable_without_valid_category',
            'report_note_without_valid_category', 'customer_dispute_marked_reportable', 'rating_only_marked_reportable',
            'not_helpful_rating_only', 'personal_information_financial_complaint',
        ], 0);
    }

    private function summaryStatusKey(string $status): string
    {
        return match ($status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE => 'likely_reportable',
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 'possibly_reportable',
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 'human_review',
            ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::UNLIKELY_REPORTABLE => 'not_reportable',
            ReviewReportabilityStatus::NOT_CHECKED => 'not_checked',
            default => 'needs_review',
        };
    }

    /** @param array<int, mixed> $values */
    private function observedValue(array $values, string $fallback): string
    {
        $values = collect($values)->map(fn (mixed $value): string => $value === null || $value === '' ? 'null' : (string) $value)->unique()->values();

        return $values->isEmpty() ? $fallback : $values->implode(',');
    }

    private function estimateRowCount(int $tenantId, ?int $reviewId = null): int
    {
        $query = Review::query()->where('tenant_id', $tenantId);
        if ($reviewId !== null) {
            $query->whereKey($reviewId);
        }

        return $query->count();
    }
}
