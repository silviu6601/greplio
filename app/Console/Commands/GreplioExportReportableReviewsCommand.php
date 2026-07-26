<?php

namespace App\Console\Commands;

use App\Constants\ReviewReportabilityStatus;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Services\Greplio\AiReplySettingsResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

#[Signature('greplio:export-reportable-reviews {--tenant=} {--limit=200} {--format=jsonl} {--all} {--status=}')]
#[Description('Export safe, tenant-scoped reportability analysis data to private application storage.')]
class GreplioExportReportableReviewsCommand extends Command
{
    public function handle(): int
    {
        $tenantId = (int) $this->option('tenant');
        $format = strtolower((string) $this->option('format'));

        if ($tenantId < 1) {
            $this->error('Provide --tenant=TENANT_ID.');

            return self::FAILURE;
        }

        if (! in_array($format, ['jsonl', 'csv'], true)) {
            $this->error('Format must be jsonl or csv.');

            return self::FAILURE;
        }

        $directory = storage_path('app/greplio/exports');
        File::ensureDirectoryExists($directory);
        $path = $directory.'/tenant-'.$tenantId.'-reportable-reviews-'.now()->format('Ymd-His').'.'.$format;
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new RuntimeException('Unable to open reportability export file.');
        }

        $query = ReviewReportabilityAnalysis::query()
            ->with(['review', 'location'])
            ->where('tenant_id', $tenantId)
            ->when(! (bool) $this->option('all'), fn ($query) => $query->where('rating', '<=', $this->tenantThreshold($tenantId)))
            ->when(filled($this->option('status')), fn ($query) => $query->where('status', (string) $this->option('status')))
            ->orderByDesc('id');

        $analyses = (bool) $this->option('all')
            ? $query->lazy(100)
            : $query->limit(max(1, min(10000, (int) $this->option('limit'))))->get();

        $counts = array_fill_keys([
            'total_exported', 'likely_reportable', 'possibly_reportable', 'human_review', 'not_reportable',
            'needs_review', 'no_matching_google_category', 'valid_google_category', 'invalid_category_normalized',
            'confirmed_google_category_count', 'no_confirmed_google_category_count',
            'best_matching_category_counts', 'category_match_strength_counts',
            'report_chance_label_counts',
        ], 0);
        $bestCategoryCounts = [];
        $matchStrengthCounts = [];
        $chanceLabelCounts = [];
        $policyStatuses = [];
        $models = [];
        $wroteHeader = false;

        foreach ($analyses as $analysis) {
            $row = $this->exportRow($analysis);

            if ($format === 'jsonl') {
                fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            } else {
                if (! $wroteHeader) {
                    fputcsv($handle, array_keys($row));
                    $wroteHeader = true;
                }

                fputcsv($handle, array_map(fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, array_values($row)));
            }

            $counts['total_exported']++;
            $counts[$this->summaryStatusKey($analysis->status)]++;
            $counts[$analysis->validGoogleReportCategory() === null ? 'no_matching_google_category' : 'valid_google_category']++;
            $counts[$analysis->validGoogleReportCategory() !== null && ($analysis->metadata['category_gate_passed'] ?? false)
                ? 'confirmed_google_category_count' : 'no_confirmed_google_category_count']++;
            $counts['invalid_category_normalized'] += (bool) ($analysis->metadata['invalid_category_normalized'] ?? false) ? 1 : 0;
            $bestCat = $analysis->bestMatchingGoogleCategoryLabel();
            $bestCategoryCounts[$bestCat] = ($bestCategoryCounts[$bestCat] ?? 0) + 1;
            $matchStr = $analysis->categoryMatchStrengthLabel();
            $matchStrengthCounts[$matchStr] = ($matchStrengthCounts[$matchStr] ?? 0) + 1;
            $chanceLabel = $analysis->reportChanceLabel();
            $chanceLabelCounts[$chanceLabel] = ($chanceLabelCounts[$chanceLabel] ?? 0) + 1;
            $policyStatus = (string) ($analysis->metadata['policy_source_status'] ?? 'unknown');
            $policyStatuses[$policyStatus] = ($policyStatuses[$policyStatus] ?? 0) + 1;
            $model = (string) ($analysis->metadata['ai_model'] ?? 'unknown');
            $models[$model] = ($models[$model] ?? 0) + 1;
        }

        fclose($handle);

        foreach ($counts as $key => $count) {
            if ($key === 'best_matching_category_counts') {
                $this->line('best_matching_category_counts: '.json_encode($bestCategoryCounts, JSON_UNESCAPED_SLASHES));
            } elseif ($key === 'category_match_strength_counts') {
                $this->line('category_match_strength_counts: '.json_encode($matchStrengthCounts, JSON_UNESCAPED_SLASHES));
            } elseif ($key === 'report_chance_label_counts') {
                $this->line('report_chance_label_counts: '.json_encode($chanceLabelCounts, JSON_UNESCAPED_SLASHES));
            } else {
                $this->line($key.': '.$count);
            }
        }
        $this->line('policy_cache_status_counts: '.json_encode($policyStatuses, JSON_UNESCAPED_SLASHES));
        $this->line('model_values_observed: '.json_encode($models, JSON_UNESCAPED_SLASHES));
        $this->line('generated_file: '.$path);

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function exportRow(ReviewReportabilityAnalysis $analysis): array
    {
        $review = $analysis->review;
        $metadata = $analysis->metadata ?? [];
        $category = (bool) ($metadata['category_gate_passed'] ?? false)
            ? $analysis->validGoogleReportCategory()
            : null;

        return [
            'tenant_id' => $analysis->tenant_id,
            'location_id' => $analysis->location_id,
            'location_name' => $analysis->location?->name,
            'location_city' => $analysis->location?->city,
            'review_id' => $analysis->review_id,
            'google_review_id' => $review?->external_review_id,
            'provider_review_id' => $review?->external_review_id,
            'reviewer_name' => $review?->reviewer_name,
            'rating' => $analysis->rating,
            'review_text' => $review?->review_text,
            'original_review_text' => $review?->original_review_text,
            'review_language' => $review?->original_language,
            'received_at' => $review?->reviewed_at?->toISOString(),
            'reviewed_at' => $review?->reviewed_at?->toISOString(),
            'report_status' => $analysis->status,
            'report_status_label' => $this->statusLabel($analysis->status),
            'google_report_category' => $category,
            'google_report_category_label' => $analysis->confirmedGoogleReportCategoryLabel(),
            'valid_google_report_category' => $category !== null,
            'suggested_report_category_label' => $analysis->suggestedReportCategoryLabel(),
            'suggested_report_category_confidence' => $analysis->suggestedReportCategoryConfidence(),
            'best_matching_google_category' => $analysis->bestMatchingGoogleCategoryLabel(),
            'category_match_strength' => $analysis->categoryMatchStrengthLabel(),
            'confirmed_google_report_category_label' => $analysis->confirmedGoogleReportCategoryLabel(),
            'report_chance_label' => $analysis->reportChanceLabel(),
            'report_chance_score' => $analysis->reportChanceScore(),
            'report_recommendation' => $analysis->reportRecommendation(),
            'visible_queue' => $analysis->visibleQueue(),
            'should_show_in_default_queue' => $analysis->shouldShowInDefaultQueue(),
            'evidence_summary' => $analysis->evidenceSummary(),
            'evidence' => implode(' | ', $analysis->customerEvidenceSnippets()),
            'evidence_quote' => $analysis->firstCustomerEvidenceSnippet(),
            'confidence_score' => $analysis->confidence_score,
            'confidence_label' => $category === null ? null : $analysis->confidence_level,
            'recommended_report_priority' => match ($analysis->status) {
                ReviewReportabilityStatus::LIKELY_REPORTABLE => 'report_now',
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 'inspect_before_reporting',
                default => null,
            },
            'owner_recommended_action' => $metadata['recommended_action'] ?? ($analysis->status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW ? 'Investigate and respond carefully' : null),
            'reportability_verdict' => $analysis->reportabilityVerdict(),
            'reportability_verdict_label' => $analysis->reportabilityVerdictLabel(),
            'experience_basis' => $analysis->experienceBasis(),
            'experience_basis_label' => $analysis->experienceBasisLabel(),
            'best_owner_action' => $analysis->bestOwnerAction(),
            'best_owner_action_label' => $analysis->bestOwnerActionLabel(),
            'evidence_pack_matched_google_category' => $analysis->evidencePack()['matched_google_category'] ?? '',
            'evidence_pack_evidence_quote' => $analysis->evidencePack()['evidence_quote'] ?? '',
            'evidence_pack_why_it_may_match' => $analysis->evidencePack()['why_it_may_match'] ?? '',
            'evidence_pack_why_google_may_reject' => $analysis->evidencePack()['why_google_may_reject'] ?? '',
            'evidence_pack_confidence_reason' => $analysis->evidencePack()['confidence_reason'] ?? '',
            'evidence_pack_suggested_report_note' => $analysis->evidencePack()['suggested_report_note'] ?? '',
            'evidence_pack_owner_action_reason' => $analysis->evidencePack()['owner_action_reason'] ?? '',
            'evidence_pack_disclaimer' => $analysis->evidencePack()['disclaimer'] ?? '',
            'why_not_reportable' => $analysis->whyNotReportable()['why_not_reportable'] ?? '',
            'safer_owner_action' => $analysis->whyNotReportable()['safer_owner_action'] ?? '',
            'suggested_public_reply_angle' => $analysis->whyNotReportable()['suggested_public_reply_angle'] ?? '',
            'avoid_reporting_because' => $analysis->whyNotReportable()['avoid_reporting_because'] ?? '',
            'report_recommendation_label' => $analysis->reportRecommendationLabel(),
            'report_recommendation_tone' => $analysis->reportRecommendationTone(),
            'suggested_google_category_label' => $analysis->suggestedGoogleCategoryLabel(),
            'category_confidence_label' => $analysis->categoryConfidenceLabel(),
            'success_estimate_label' => $analysis->successEstimateLabel(),
            'owner_explanation' => $analysis->ownerExplanation(),
            'next_step_label' => $analysis->nextStepLabel(),
            'strict_policy_verdict_label' => $analysis->strictPolicyVerdictLabel(),
            'manual_status' => $analysis->report_status,
            'reported_manually_at' => $analysis->manually_reported_at?->toISOString(),
            'resolved_at' => $analysis->report_status === 'removed' ? $analysis->updated_at?->toISOString() : null,
            'dismissed_at' => $analysis->report_status === 'no_action' ? $analysis->updated_at?->toISOString() : null,
            'report_note' => $analysis->canCopyReportNote() ? ($analysis->augmentedReportNote() ?? $analysis->suggested_report_note) : null,
            'owner_internal_note' => $metadata['owner_internal_note'] ?? null,
            'no_matching_google_category_reason' => $category === null ? ($metadata['no_matching_google_category_reason'] ?? 'No matching Google report category.') : null,
            'policy_cache_status' => $metadata['policy_source_status'] ?? null,
            'reportability_rating_threshold' => $this->thresholdForAnalysis($analysis),
            'above_reportability_threshold' => (int) $analysis->rating > $this->thresholdForAnalysis($analysis),
            'threshold_source' => $this->thresholdSourceForAnalysis($analysis),
            'policy_source' => $analysis->policySource(),
            'policy_checked_at' => $metadata['policy_last_checked_at'] ?? null,
            'policy_category_version' => $metadata['policy_category_version'] ?? $analysis->policy_source_version,
            'policy_source_url' => $metadata['policy_source_url'] ?? null,
            'ai_enabled_resolved' => (bool) ($metadata['ai_enabled_resolved'] ?? false),
            'ai_enabled_source' => $metadata['ai_enabled_source'] ?? null,
            'ai_model' => $metadata['ai_model'] ?? $metadata['model'] ?? null,
            'ai_reasoning_effort' => $metadata['ai_reasoning_effort'] ?? $metadata['reasoning_effort'] ?? null,
            'ai_max_output_tokens' => $metadata['ai_max_output_tokens'] ?? $metadata['max_output_tokens'] ?? null,
            'analysis_model' => $metadata['model'] ?? null,
            'analysis_source' => $metadata['analysis_source'] ?? $metadata['provider_used'] ?? 'unknown',
            'analysis_mode' => $metadata['analysis_mode'] ?? 'deterministic',
            'analysis_reasoning_effort' => $metadata['reasoning_effort'] ?? null,
            'analysis_max_output_tokens' => $metadata['max_output_tokens'] ?? null,
            'analysis_prompt_version' => $metadata['prompt_version'] ?? $analysis->analysis_version,
            'fallback_used' => (bool) ($metadata['fallback_used'] ?? false),
            'fallback_reason' => $metadata['safe_failure_reason'] ?? ((bool) ($metadata['fallback_used'] ?? false) ? $metadata['provider_used'] : null),
            'deterministic_backup_category' => (bool) ($metadata['fallback_used'] ?? false) ? ($metadata['rejected_category'] ?? $metadata['analyzer_suggested_google_category'] ?? null) : null,
            'fallback_policy_pack_version' => $metadata['fallback_policy_pack_version'] ?? null,
            'invalid_category_normalized' => (bool) ($metadata['invalid_category_normalized'] ?? false),
            'category_gate_rejected' => (bool) ($metadata['category_gate_rejected'] ?? false),
            'rejected_category' => $metadata['rejected_category'] ?? null,
            'analyzer_suggested_google_category' => $metadata['analyzer_suggested_google_category'] ?? $metadata['rejected_category'] ?? null,
            'rejected_category_reason' => $metadata['rejected_category_reason'] ?? null,
            'category_gate_passed' => (bool) ($metadata['category_gate_passed'] ?? false),
            'reportability_guardrail_reason' => $metadata['reportability_guardrail_reason'] ?? null,
            'report_chance_guardrail' => $analysis->reportChanceGuardrail(),
            'created_at' => $analysis->created_at?->toISOString(),
            'updated_at' => $analysis->updated_at?->toISOString(),
        ];
    }

    private function summaryStatusKey(string $status): string
    {
        return match ($status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE => 'likely_reportable',
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 'possibly_reportable',
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 'human_review',
            ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::UNLIKELY_REPORTABLE => 'not_reportable',
            default => 'needs_review',
        };
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            ReviewReportabilityStatus::LIKELY_REPORTABLE => 'Report now',
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 'Inspect before reporting',
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 'Inspect',
            ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::UNLIKELY_REPORTABLE => 'Not reportable',
            default => 'Needs review',
        };
    }

    private function tenantThreshold(int $tenantId): int
    {
        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            return 3;
        }

        return app(AiReplySettingsResolver::class)->resolve($tenant)->requireApprovalForRatingLte ?? 3;
    }

    private function thresholdForAnalysis(ReviewReportabilityAnalysis $analysis): int
    {
        return $this->tenantThreshold($analysis->tenant_id);
    }

    private function thresholdSourceForAnalysis(ReviewReportabilityAnalysis $analysis): string
    {
        $tenant = Tenant::query()->find($analysis->tenant_id);

        if ($tenant === null) {
            return 'default';
        }

        $threshold = app(AiReplySettingsResolver::class)->resolve($tenant)->requireApprovalForRatingLte;

        return $threshold === null || $threshold === 3 ? 'default' : 'brand_voice_settings';
    }
}
