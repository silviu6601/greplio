<?php

namespace App\Services\Greplio;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityEventType;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Constants\ReviewReportSuccessChance;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewReportabilityEvent;
use App\Models\User;
use App\Services\Greplio\ReviewReportability\DeterministicReviewReportabilityAnalyzer;
use App\Services\Greplio\ReviewReportability\GoogleReviewCategoryGate;
use App\Services\Greplio\ReviewReportability\OpenAiReviewReportabilityAnalyzer;
use App\Services\Greplio\ReviewReportability\ReviewReportabilityAnalyzerInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ReviewReportabilityService
{
    private const VERSION = 'v1';

    private const STOP_WORDS = [
        'a', 'an', 'the', 'and', 'or', 'but', 'in', 'on', 'at', 'to', 'for',
        'of', 'with', 'from', 'by', 'as', 'is', 'are', 'was', 'were', 'be',
        'been', 'being', 'have', 'has', 'had', 'do', 'does', 'did', 'will',
        'would', 'could', 'should', 'may', 'might', 'can', 'shall', 'you',
        'your', 'yours', 'we', 'our', 'ours', 'they', 'them', 'their', 'it',
        'its', 'he', 'she', 'him', 'her', 'his', 'hers', 'me', 'my', 'mine',
        'us', 'i', 'not', 'no', 'so', 'if', 'than', 'then', 'also', 'very',
        'just', 'now', 'here', 'there', 'when', 'where', 'how', 'all', 'this',
        'that', 'these', 'those', 'am', 'too', 'up', 'down', 'out', 'off',
        'over', 'about', 'into', 'some', 'any', 'each', 'every',
    ];

    public function __construct(
        private GoogleReviewPolicySourceService $policySourceService,
        private ReviewOriginalUrlService $reviewOriginalUrlService,
        private DeterministicReviewReportabilityAnalyzer $deterministicAnalyzer,
        private OpenAiReviewReportabilityAnalyzer $openAiAnalyzer,
        private AiReplySettingsResolver $aiReplySettingsResolver,
        private GoogleReviewCategoryGate $categoryGate,
    ) {}

    public function analyzeReview(Review $review, bool $force = false, ?string $provider = null): ReviewReportabilityAnalysis
    {
        $review->loadMissing(['location', 'latestAnalysisResult']);

        $isRatingOnly = blank($review->review_text) && blank($review->original_review_text);

        if (! $force && ! $this->shouldAnalyzeByDefault($review) && ! $isRatingOnly) {
            return $this->notCheckedAnalysis($review, 'rating_above_default_threshold');
        }

        $existing = ReviewReportabilityAnalysis::query()
            ->where('review_id', $review->id)
            ->where('analysis_version', self::VERSION)
            ->first();

        $inputHash = $this->inputHash($review);

        if ($existing !== null
            && ! $force
            && $existing->status !== ReviewReportabilityStatus::NOT_CHECKED
            && ($existing->metadata['input_hash'] ?? null) === $inputHash) {
            return $existing;
        }

        $policySnapshot = $this->policySourceService->snapshot();
        $policySourceVersion = (string) $policySnapshot['policy_snapshot_version'];
        $analysis = $this->safeAnalyze($review, $provider, $policySourceVersion);
        $reportUrl = $this->reviewOriginalUrlService->safeUrlForReview($review);
        $latestAnalysisResult = $review->latestAnalysisResult;

        $record = ReviewReportabilityAnalysis::query()->updateOrCreate([
            'review_id' => $review->id,
            'analysis_version' => self::VERSION,
        ], [
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_analysis_result_id' => $latestAnalysisResult?->id,
            'policy_source_version' => $policySourceVersion,
            'rating' => (int) $review->rating,
            'status' => $analysis['status'],
            'recommended_policy_category' => $analysis['recommended_policy_category'],
            'confidence_score' => $analysis['confidence_score'],
            'confidence_level' => $analysis['confidence_level'],
            'evidence_snippets' => $analysis['evidence_snippets'],
            'matched_signals' => $analysis['matched_signals'],
            'missing_evidence' => $analysis['missing_evidence'],
            'recommended_google_reason' => $analysis['recommended_google_reason'],
            'suggested_report_note' => $analysis['suggested_report_note'],
            'suggested_public_response' => $analysis['suggested_public_response'],
            'owner_action_checklist' => $analysis['owner_action_checklist'],
            'disclaimer' => $analysis['disclaimer'],
            'report_url' => $reportUrl,
            'original_review_url_present' => $reportUrl !== null,
            'report_status' => $existing?->report_status ?? ReviewReportStatus::NOT_REPORTED,
            'manually_reported_at' => $existing?->manually_reported_at,
            'manually_reported_by' => $existing?->manually_reported_by,
            'metadata' => array_merge($this->safeMetadata($analysis['metadata'] ?? []), [
                'input_hash' => $inputHash,
                'policy_source_version' => $policySourceVersion,
                'policy_snapshot_version' => $policySourceVersion,
                'policy_last_checked_at' => $policySnapshot['policy_last_checked_at'],
                'policy_source_status' => $policySnapshot['policy_source_status'],
                'policy_sources' => $policySnapshot['policy_sources'],
                'policy_warnings' => $policySnapshot['warnings'],
                'fallback_policy_pack_version' => $policySnapshot['fallback_policy_pack_version'] ?? null,
                'policy_category_version' => $policySnapshot['policy_category_version'] ?? $policySourceVersion,
                'policy_source_url' => data_get($policySnapshot, 'policy_sources.0.url'),
            ]),
        ]);

        $this->recordEvent(
            $record,
            ReviewReportabilityEventType::ANALYZED,
            $existing?->status,
            $record->status,
            'Review reportability analyzed.',
            null,
            ['provider_used' => (string) ($record->metadata['provider_used'] ?? $record->metadata['analyzer'] ?? 'deterministic_v1')],
        );

        return $record->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function previewReviewAnalysis(Review $review, ?string $provider = null): array
    {
        $review->loadMissing(['location', 'latestAnalysisResult']);

        $policySnapshot = $this->policySourceService->snapshot();
        $policySourceVersion = (string) $policySnapshot['policy_snapshot_version'];
        $analysis = $this->safeAnalyze($review, $provider, $policySourceVersion);

        return array_merge($analysis, [
            'policy_source_version' => $policySourceVersion,
            'policy_source_status' => $policySnapshot['policy_source_status'],
            'policy_last_checked_at' => $policySnapshot['policy_last_checked_at'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function analyzeLowRatingReviewsForLocation(Location $location, array $filters = []): array
    {
        $ratingMax = (int) ($filters['rating_max'] ?? $this->aiReplySettingsResolver->resolve($location->tenant, $location)->requireApprovalForRatingLte ?? 3);
        $force = (bool) ($filters['force'] ?? false);
        $provider = isset($filters['provider']) ? (string) $filters['provider'] : null;
        $dryRun = (bool) ($filters['dry_run'] ?? false);

        $counts = $this->emptyCounts();

        $query = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('rating', '<=', $ratingMax)
            ->orderBy('id');

        if (filled($filters['review_id'] ?? null)) {
            $query->whereKey((int) $filters['review_id']);
        }

        $query->chunkById(100, function ($reviews) use (&$counts, $force, $provider, $dryRun): void {
            foreach ($reviews as $review) {
                $counts['checked']++;

                if (! $force && ! $this->shouldAnalyzeByDefault($review)) {
                    $counts['skipped']++;

                    continue;
                }

                if ($dryRun) {
                    $counts['analyzed']++;

                    continue;
                }

                $analysis = $this->analyzeReview($review, $force, $provider);
                $counts['analyzed']++;
                $counts[$analysis->status] = ($counts[$analysis->status] ?? 0) + 1;
            }
        });

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function markManuallyReported(ReviewReportabilityAnalysis $analysis, User $user, array $metadata = []): ReviewReportabilityAnalysis
    {
        $this->authorizeTenantUser($analysis, $user);

        $fromStatus = $analysis->report_status;
        $analysis->update([
            'manually_reported_at' => now(),
            'manually_reported_by' => $user->id,
            'report_status' => ReviewReportStatus::REPORTED_MANUALLY,
            'metadata' => array_merge($analysis->metadata ?? [], [
                'manual_report_metadata' => $this->safeMetadata($metadata),
            ]),
        ]);

        $this->recordEvent(
            $analysis->refresh(),
            ReviewReportabilityEventType::MARKED_MANUALLY_REPORTED,
            $fromStatus,
            ReviewReportStatus::REPORTED_MANUALLY,
            'Review marked as manually reported.',
            $user,
            $metadata,
        );

        return $analysis->refresh();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function updateReportStatus(ReviewReportabilityAnalysis $analysis, string $status, ?User $user = null, array $metadata = []): ReviewReportabilityAnalysis
    {
        if (! array_key_exists($status, ReviewReportStatus::options())) {
            throw new \InvalidArgumentException('Unsupported review report status.');
        }

        if ($user !== null) {
            $this->authorizeTenantUser($analysis, $user);
        }

        $fromStatus = $analysis->report_status;
        $attributes = [
            'report_status' => $status,
            'metadata' => array_merge($analysis->metadata ?? [], [
                'latest_status_metadata' => $this->safeMetadata($metadata),
            ]),
        ];

        if ($status === ReviewReportStatus::NOT_REPORTED) {
            /*
             * Reopening a case returns it to the needs-review queue, so the
             * "reported on" tracking must not linger and contradict the status.
             * The transition itself stays auditable through ReviewReportabilityEvent.
             */
            $attributes['manually_reported_at'] = null;
            $attributes['manually_reported_by'] = null;
        }

        $analysis->update($attributes);

        $this->recordEvent(
            $analysis->refresh(),
            ReviewReportabilityEventType::STATUS_UPDATED,
            $fromStatus,
            $status,
            'Manual Google report status updated.',
            $user,
            $metadata,
        );

        return $analysis->refresh();
    }

    public function recordCopyEvent(ReviewReportabilityAnalysis $analysis, string $eventType, ?User $user = null): void
    {
        if (! in_array($eventType, [ReviewReportabilityEventType::NOTE_COPIED, ReviewReportabilityEventType::RESPONSE_COPIED], true)) {
            return;
        }

        $this->recordEvent($analysis, $eventType, null, null, 'Recommendation text copied.', $user);
    }

    /**
     * @return array<string, int>
     */
    public function emptyCounts(): array
    {
        return [
            'checked' => 0,
            'analyzed' => 0,
            'skipped' => 0,
            ReviewReportabilityStatus::LIKELY_REPORTABLE => 0,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE => 0,
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE => 0,
            ReviewReportabilityStatus::UNLIKELY_REPORTABLE => 0,
            ReviewReportabilityStatus::NOT_REPORTABLE => 0,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW => 0,
        ];
    }

    public function shouldAnalyzeByDefault(Review $review, ?int $ratingThreshold = null): bool
    {
        $threshold = $ratingThreshold ?? $this->approvalThresholdForReview($review);

        return ((int) $review->rating >= 1 && (int) $review->rating <= $threshold)
            || $this->hasStrongPolicySignal($review);
    }

    public function approvalThresholdForReview(Review $review): int
    {
        $threshold = $this->aiReplySettingsResolver->resolveForReview($review)->requireApprovalForRatingLte;

        return max(1, min(5, (int) ($threshold ?? 3)));
    }

    public function hasStrongPolicySignal(Review $review): bool
    {
        $text = $this->normalizedReviewText($review);

        return Str::contains($text, [
            'wrong business', 'wrong location', 'not about this business', 'visit my website', 'promo code',
            'fuck', 'shit', 'bitch', 'asshole', 'porn', 'sexually explicit', 'kill yourself', 'how to make a bomb',
            'go back to your country', 'home address', 'social security', 'credit card',
        ]) || preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text) === 1
            || preg_match('/(?:\+?\d[\s().-]*){10,}/', $text) === 1
            || $this->looksRepeated($text);
    }

    public function shouldAutoAnalyzeSyncedReview(Review $review): bool
    {
        return $this->shouldAnalyzeByDefault($review);
    }

    public function isCustomerDispute(Review $review): bool
    {
        return $this->containsCustomerDispute($this->normalizedReviewText($review));
    }

    private function looksRepeated(string $text): bool
    {
        $words = str_word_count($text, 1);

        $meaningful = array_filter($words, function (string $word): bool {
            return ! in_array(strtolower($word), self::STOP_WORDS, true) && strlen($word) > 1;
        });

        if (count($meaningful) < 4) {
            return false;
        }

        // For short texts (< 12 meaningful words), use original simple threshold:
        // any non-stop word appearing 4+ times is suspicious.
        if (count($meaningful) < 12) {
            return max(array_count_values($meaningful)) >= 4;
        }

        // For longer texts, check for consecutive repetition of the same word
        // to avoid false positives from natural word frequency in detailed reviews.
        $consecutive = 1;
        $maxConsecutive = 1;
        $prev = null;
        foreach ($words as $word) {
            $low = strtolower($word);
            if (in_array($low, self::STOP_WORDS, true) || strlen($word) <= 1) {
                $prev = null;

                continue;
            }
            if ($low === $prev) {
                $consecutive++;
                $maxConsecutive = max($maxConsecutive, $consecutive);
            } else {
                $consecutive = 1;
            }
            $prev = $low;
        }

        return $maxConsecutive >= 4;
    }

    /**
     * @return array<string, mixed>
     */
    private function safeAnalyze(Review $review, ?string $provider, string $policySourceVersion): array
    {
        $requestedProvider = $this->requestedProvider($provider, $review);
        $analyzer = $this->analyzer($requestedProvider, $review);
        $aiSettings = $this->aiReplySettingsResolver->resolveForReview($review);
        $aiConfigured = $this->openAiConfigured($review);
        $aiAttempted = $analyzer instanceof OpenAiReviewReportabilityAnalyzer;
        $aiEnabledSource = $aiSettings->source === 'config' ? 'env' : $aiSettings->source;
        $context = [
            'policy_summaries' => $this->policySourceService->safePolicySummaries(),
            'policy_rule_pack' => $this->policySourceService->safePolicyRulePack(),
            'prompt_version' => config('services.greplio.review_reportability_prompt_version', 'v2'),
            'policy_source_version' => $policySourceVersion,
        ];

        try {
            $analysis = $this->validatedAnalysis($analyzer->analyze($review, $context), $review);
            $aiSuccess = true;
            $analysis['metadata'] = array_merge($analysis['metadata'] ?? [], [
                'analysis_trigger' => null,
                'ai_enabled_resolved' => $aiConfigured,
                'ai_enabled_source' => $aiEnabledSource,
                'ai_disabled_reason' => ! $aiAttempted ? ($aiConfigured ? null : 'ai_not_configured') : null,
                'provider_attempted' => $aiAttempted,
                'provider_succeeded' => $aiSuccess,
                'provider_requested' => $requestedProvider,
                'provider_used' => $analyzer instanceof OpenAiReviewReportabilityAnalyzer ? 'openai_v1' : 'deterministic_v1',
                'analysis_source' => $analyzer instanceof OpenAiReviewReportabilityAnalyzer ? 'openai_v1' : 'deterministic_v1',
                'analysis_mode' => $analyzer instanceof OpenAiReviewReportabilityAnalyzer ? 'ai_first' : 'deterministic',
                'fallback_used' => false,
                'safe_failure_reason' => null,
                'prompt_version' => (string) $context['prompt_version'],
                'policy_source_version' => $policySourceVersion,
                'ai_enabled_resolved' => $aiConfigured,
                'ai_enabled_source' => $aiEnabledSource,
                'ai_model' => config('services.greplio.review_reportability_model'),
                'ai_reasoning_effort' => config('services.greplio.review_reportability_reasoning_effort') ?: 'low',
                'ai_max_output_tokens' => config('services.greplio.review_reportability_max_output_tokens'),
            ]);

            return $analysis;
        } catch (Throwable $exception) {
            if ($analyzer instanceof DeterministicReviewReportabilityAnalyzer) {
                throw $exception;
            }

            $safeFailureReason = $this->safeFailureReason($exception);

            $aiSuccess = false;
            Log::warning('greplio.review_reportability.ai_fallback', [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'analysis_trigger' => null,
                'ai_enabled_resolved' => $aiConfigured,
                'ai_enabled_source' => $aiEnabledSource,
                'provider_attempted' => $aiAttempted,
                'provider_succeeded' => false,
                'exception_class' => $exception::class,
                'safe_failure_reason' => $safeFailureReason,
            ]);

            $analysis = $this->validatedAnalysis($this->deterministicAnalyzer->analyze($review, $context), $review);
            $analysis['metadata'] = array_merge($analysis['metadata'] ?? [], [
                'analysis_trigger' => null,
                'ai_enabled_resolved' => $aiConfigured,
                'ai_enabled_source' => $aiEnabledSource,
                'ai_disabled_reason' => null,
                'provider_attempted' => $aiAttempted,
                'provider_succeeded' => $aiSuccess,
                'provider_requested' => $requestedProvider,
                'provider_used' => 'deterministic_v1',
                'analysis_source' => 'deterministic_fallback',
                'analysis_mode' => 'ai_first',
                'fallback_used' => true,
                'safe_failure_reason' => $safeFailureReason,
                'prompt_version' => (string) $context['prompt_version'],
                'policy_source_version' => $policySourceVersion,
                'ai_enabled_resolved' => $aiConfigured,
                'ai_enabled_source' => $aiEnabledSource,
                'ai_model' => config('services.greplio.review_reportability_model'),
                'ai_reasoning_effort' => config('services.greplio.review_reportability_reasoning_effort') ?: 'low',
                'ai_max_output_tokens' => config('services.greplio.review_reportability_max_output_tokens'),
            ]);

            return $analysis;
        }
    }

    private function requestedProvider(?string $provider, Review $review): string
    {
        if (in_array($provider, ['deterministic', 'openai'], true)) {
            return $provider;
        }

        if ($this->openAiConfigured($review)) {
            return 'openai';
        }

        return 'deterministic';
    }

    private function analyzer(string $provider, Review $review): ReviewReportabilityAnalyzerInterface
    {
        if ($provider === 'openai' && $this->openAiConfigured($review)) {
            return $this->openAiAnalyzer;
        }

        return $this->deterministicAnalyzer;
    }

    private function openAiConfigured(Review $review): bool
    {
        return (bool) config('services.greplio.review_reportability_ai_enabled', false)
            && filled(config('services.greplio.openai_api_key', config('services.openai.api_key')))
            && $this->openAiAnalyzer->isConfigured($review);
    }

    /**
     * @param  array<string, mixed>  $analysis
     * @return array<string, mixed>
     */
    private function validatedAnalysis(array $analysis, Review $review): array
    {
        $status = (string) ($analysis['status'] ?? ReviewReportabilityStatus::NOT_REPORTABLE);

        if (! array_key_exists($status, ReviewReportabilityStatus::options())) {
            $status = ReviewReportabilityStatus::NOT_REPORTABLE;
        }

        $category = $this->safeGoogleReportCategory($analysis['google_report_category'] ?? $analysis['recommended_policy_category'] ?? $analysis['category'] ?? null);
        $proposedCategory = $category;
        $evidence = $this->customerEvidenceSnippets($review, $status, $category, $this->safeStringList($analysis['evidence_snippets'] ?? $analysis['evidence'] ?? []));
        $suggestedReportNote = $this->safeString($analysis['suggested_report_note'] ?? null);
        $metadata = $this->safeMetadata((array) ($analysis['metadata'] ?? []));
        $gate = $this->categoryGate->evaluate($category, (string) ($review->review_text ?: $review->original_review_text));
        $isRatingOnly = blank($review->review_text) && blank($review->original_review_text);
        $isCustomerDispute = $this->containsCustomerDispute($this->normalizedReviewText($review));

        if ($category !== null && ! $gate['passed']) {
            $status = ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW;
            $category = null;
            $suggestedReportNote = null;
            $evidence = $this->gateRejectedEvidence($review, $proposedCategory, $isCustomerDispute);
            $metadata = array_merge($metadata, [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'rejected_category' => $proposedCategory,
                'analyzer_suggested_google_category' => $proposedCategory,
                'rejected_category_reason' => $gate['reason'],
                'reportability_guardrail_reason' => $gate['reason'],
            ]);
        } elseif ($category !== null) {
            $metadata['category_gate_rejected'] = false;
            $metadata['category_gate_passed'] = true;
            $metadata['reportability_guardrail_reason'] = 'Deterministic category gate passed.';
        } else {
            $metadata['category_gate_rejected'] = false;
            $metadata['category_gate_passed'] = false;
            $metadata['reportability_guardrail_reason'] = 'No Google report category was proposed.';
        }

        $gateRejected = (bool) ($metadata['category_gate_rejected'] ?? false);

        if ($category === null && $status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW && ! $gateRejected) {
            $status = $this->fallbackStatusWithoutValidCategory($review);
        }

        if ($category !== null && $status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW) {
            $status = ReviewReportabilityStatus::POSSIBLY_REPORTABLE;
        }

        if (in_array($status, [ReviewReportabilityStatus::POSSIBLY_REPORTABLE, ReviewReportabilityStatus::LIKELY_REPORTABLE], true)
            && ($category === null || ! $this->hasUsefulEvidence($evidence) || blank($suggestedReportNote))) {
            $status = $this->fallbackStatusWithoutValidCategory($review);
            $category = null;
            $suggestedReportNote = null;
            $evidence = $this->customerEvidenceSnippets($review, $status, null, $evidence);
        }

        if ($isRatingOnly) {
            $status = (int) $review->rating <= $this->approvalThresholdForReview($review)
                ? ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE
                : ReviewReportabilityStatus::NOT_REPORTABLE;
            $category = null;
            $suggestedReportNote = null;
            $evidence = ['Rating-only review; no visible text showing a Google policy violation.'];
        } elseif (in_array($status, [ReviewReportabilityStatus::NOT_REPORTABLE, ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE], true)) {
            $category = null;
            $suggestedReportNote = null;
            $status = $isCustomerDispute ? ReviewReportabilityStatus::NOT_REPORTABLE : $status;
            $evidence = $this->notReportableEvidence($review, $isCustomerDispute);
        }

        if ($status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW && $category === null) {
            $suggestedReportNote = null;
            // Keep gate-rejected specific evidence; only override if using fallback
            $hasSpecificEvidence = collect($evidence)->contains(fn (string $s): bool => $s !== ReviewReportabilityAnalysis::FALLBACK_EVIDENCE && ! str_contains($s, 'Serious allegation'));
            if (! $hasSpecificEvidence) {
                $evidence = $this->customerEvidenceSnippets($review, $status, null, $evidence);
            }
        }

        $confidenceScore = max(0, min(100, (int) ($analysis['confidence_score'] ?? $analysis['confidence'] ?? 0)));
        $confidenceLevel = $this->safeString($analysis['confidence_level'] ?? null);

        if ($category === null) {
            $confidenceLevel = $gateRejected ? 'low' : null;
        } elseif ($status === ReviewReportabilityStatus::LIKELY_REPORTABLE) {
            $confidenceLevel = 'high';
            $confidenceScore = max(70, $confidenceScore);
        } elseif ($status === ReviewReportabilityStatus::POSSIBLY_REPORTABLE) {
            $confidenceLevel = 'medium';
            $confidenceScore = max(45, min(69, $confidenceScore));
        }

        $reportSuccessChance = match (true) {
            $category !== null && $status === ReviewReportabilityStatus::LIKELY_REPORTABLE => ReviewReportSuccessChance::HIGH,
            $category !== null && $status === ReviewReportabilityStatus::POSSIBLY_REPORTABLE => ReviewReportSuccessChance::MEDIUM,
            $category !== null => ReviewReportSuccessChance::LOW,
            $gateRejected && $proposedCategory === GoogleReviewReportCategory::LOW_QUALITY_INFORMATION && ! $isCustomerDispute => ReviewReportSuccessChance::VERY_LOW,
            $gateRejected && $isCustomerDispute => ReviewReportSuccessChance::VERY_LOW,
            $gateRejected => ReviewReportSuccessChance::LOW,
            $isCustomerDispute => ReviewReportSuccessChance::VERY_LOW,
            default => ReviewReportSuccessChance::VERY_LOW,
        };

        $metadata['report_success_chance'] = $reportSuccessChance;

        // Customer-facing score (1–100) derived from chance tier + confidence.
        $metadata['report_chance_score'] = $this->computeReportChanceScore(
            $reportSuccessChance,
            $confidenceScore,
            $review,
            $isRatingOnly,
            $isCustomerDispute,
            $gateRejected
        );

        // Suggested category metadata for customer display and export.
        $bestCategory = $this->determineBestCategory($review, $category, $proposedCategory, $gate, $gateRejected);
        $metadata['best_matching_google_category'] = $bestCategory;
        $metadata['category_match_strength'] = $this->determineMatchStrength($category, $gate, $gateRejected, $isRatingOnly);
        $metadata['suggested_report_category'] = $bestCategory;
        $metadata['suggested_report_category_confidence'] = $metadata['category_match_strength'];

        if ($isRatingOnly) {
            $metadata['recommended_action'] = (int) $review->rating <= $this->approvalThresholdForReview($review)
                ? 'Review before replying'
                 : 'No report action';
            $metadata['owner_internal_note'] = 'Rating-only review; no visible Google policy evidence.';
            $metadata['no_matching_google_category_reason'] = 'Rating-only review; no visible Google policy evidence.';
            // Rating-only low-star: pin score to 5–15.
            if ((int) $review->rating <= $this->approvalThresholdForReview($review)) {
                $metadata['report_chance_score'] = min(15, max(5, (int) $review->rating * 3));
                $metadata['report_success_chance'] = ReviewReportSuccessChance::VERY_LOW;
            }
        } elseif ($category === null && $isCustomerDispute) {
            $metadata['owner_internal_note'] = 'Customer dispute/allegation, but no visible Google report-category violation.';
            $metadata['recommended_action'] = 'Respond normally or dismiss from reportability review';
            $metadata['no_matching_google_category_reason'] = 'Customer dispute/allegation, but no visible Google report-category violation.';
        } elseif ($category === null && $status === ReviewReportabilityStatus::NOT_REPORTABLE) {
            $metadata['owner_internal_note'] = 'No clear Google-reportable evidence was found. Monitor only or respond normally.';
            $metadata['recommended_action'] = 'Monitor only / respond normally';
            $metadata['no_matching_google_category_reason'] = 'No clear Google policy evidence found.';
        }

        return [
            'status' => $status,
            'recommended_policy_category' => $category,
            'confidence_score' => $confidenceScore,
            'confidence_level' => $confidenceLevel,
            'evidence_snippets' => $evidence,
            'matched_signals' => $this->safeStringList($analysis['matched_signals'] ?? []),
            'missing_evidence' => $this->safeStringList($analysis['missing_evidence'] ?? []),
            'recommended_google_reason' => $category === null ? GoogleReviewReportCategory::label(null) : $this->safeString($analysis['recommended_google_reason'] ?? $analysis['recommended_reason'] ?? null),
            'suggested_report_note' => $suggestedReportNote,
            'suggested_public_response' => $this->safeString($analysis['suggested_public_response'] ?? $analysis['public_response_suggestion'] ?? null),
            'owner_action_checklist' => $this->safeStringList($analysis['owner_action_checklist'] ?? []),
            'disclaimer' => $this->safeString($analysis['disclaimer'] ?? null),
            'metadata' => $metadata,
        ];
    }

    private function notCheckedAnalysis(Review $review, string $reason): ReviewReportabilityAnalysis
    {
        return ReviewReportabilityAnalysis::query()->updateOrCreate([
            'review_id' => $review->id,
            'analysis_version' => self::VERSION,
        ], [
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'rating' => (int) $review->rating,
            'status' => ReviewReportabilityStatus::NOT_CHECKED,
            'confidence_score' => 0,
            'confidence_level' => null,
            'evidence_snippets' => [],
            'matched_signals' => [],
            'missing_evidence' => ['Review rating is above the default reportability threshold.'],
            'recommended_google_reason' => null,
            'suggested_report_note' => null,
            'suggested_public_response' => null,
            'owner_action_checklist' => [],
            'disclaimer' => 'Greplio does not report reviews automatically. Google decides whether a review violates policy.',
            'metadata' => [
                'analyzer' => 'deterministic_v1',
                'provider_requested' => 'deterministic',
                'provider_used' => 'deterministic_v1',
                'fallback_used' => false,
                'safe_failure_reason' => null,
                'prompt_version' => (string) config('services.greplio.review_reportability_prompt_version', 'v2'),
                'model' => $this->aiReplySettingsResolver->resolveForReview($review)->model ?? config('services.greplio.review_reportability_model'),
                'reasoning_effort' => $this->aiReplySettingsResolver->resolveForReview($review)->reasoningEffort ?: 'low',
                'max_output_tokens' => $this->aiReplySettingsResolver->resolveForReview($review)->maxOutputTokens,
                'input_hash' => $this->inputHash($review),
                'skip_reason' => $reason,
                'policy_source_status' => $this->policySourceService->snapshot()['policy_source_status'],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function safeMetadata(array $metadata): array
    {
        return Arr::except($metadata, [
            'raw_payload',
            'provider_raw_payload',
            'provider_raw_payloads',
            'profile_url',
            'profile_image_url',
            'reviewer_profile_url',
            'reviewer_profile_image_url',
            'api_key',
            'authorization',
            'token',
            'secret',
            'prompt',
            'instructions',
            'system_prompt',
            'user_prompt',
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function safeStringList(mixed $value): array
    {
        return collect((array) $value)
            ->filter(fn (mixed $item): bool => is_scalar($item) && filled((string) $item))
            ->map(fn (mixed $item): string => str((string) $item)->squish()->limit(240, '')->toString())
            ->values()
            ->all();
    }

    private function safeString(mixed $value): ?string
    {
        if (! is_scalar($value) || blank((string) $value)) {
            return null;
        }

        return str((string) $value)->squish()->limit(1200, '')->toString();
    }

    private function safeGoogleReportCategory(mixed $value): ?string
    {
        return GoogleReviewReportCategory::validValue($value);
    }

    /**
     * @param  array<int, string>  $evidence
     * @return array<int, string>
     */
    private function customerEvidenceSnippets(Review $review, string $status, ?string $category, array $evidence): array
    {
        $snippets = collect($evidence)
            ->reject(fn (string $snippet): bool => ReviewReportabilityAnalysis::isInternalEvidenceSnippet($snippet))
            ->values()
            ->all();

        if ($status === ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW && $category === null) {
            if (in_array('Service or customer dispute; not clearly reportable under Google categories.', $snippets, true)) {
                return ['Service or customer dispute; not clearly reportable under Google categories.'];
            }

            return ['Serious allegation, but no clear Google report category.'];
        }

        return $snippets === [] ? [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE] : $snippets;
    }

    /**
     * @param  array<int, string>  $evidence
     */
    private function hasUsefulEvidence(array $evidence): bool
    {
        return collect($evidence)->contains(fn (string $snippet): bool => $snippet !== ReviewReportabilityAnalysis::FALLBACK_EVIDENCE);
    }

    private function fallbackStatusWithoutValidCategory(Review $review): string
    {
        $text = $this->normalizedReviewText($review);

        if (blank($text)) {
            return ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE;
        }

        if ($this->containsNormalComplaint($text)) {
            return ReviewReportabilityStatus::NOT_REPORTABLE;
        }

        return (int) $review->rating <= 2
            ? ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE
            : ReviewReportabilityStatus::NOT_REPORTABLE;
    }

    private function normalizedReviewText(Review $review): string
    {
        return Str::of((string) ($review->review_text ?: $review->original_review_text))
            ->lower()
            ->squish()
            ->toString();
    }

    private function containsCustomerDispute(string $text): bool
    {
        if (Str::contains($text, [
            'scam',
            'false advertising',
            'they lied',
            'misleading',
            'overbooking',
            'overbooked',
            'fraud',
            'bait and switch',
            'stolen money',
            'stole my money',
            'lawyer',
            'legal action',
            'discriminated against',
            'discrimination',
            'unsafe',
            'not safe',
            'safety concern',
            'safety issue',
            'regulator',
            'refund',
            'no response',
            'did not respond',
            'reservation issue',
            'reservation was not honored',
            'tickets not honored',
            'ticket was not honored',
        ])) {
            return true;
        }

        if (Str::contains($text, ['paid ticket', 'paid tickets', 'purchased ticket', 'purchased tickets'])
            && Str::contains($text, ['reservation', 'line', 'access', 'admission', 'refund', 'no response', 'did not respond', 'advertised'])) {
            return true;
        }

        if (Str::contains($text, ['reservation', 'event access', 'refund'])
            && Str::contains($text, ['failed', 'failure', 'not honored', 'denied', 'no response', 'did not respond', 'overbook'])) {
            return true;
        }

        return Str::contains($text, ['charged twice', 'unauthorized charge', 'payment dispute']);
    }

    private function containsNormalComplaint(string $text): bool
    {
        return Str::contains($text, [
            'appointment',
            'order',
            'visited',
            'called',
            'booking',
            'reservation',
            'staff',
            'manager',
            'service',
            'food',
            'room',
            'price',
            'refund',
            'wait',
            'delivery',
            'slow',
            'rude',
            'cold',
            'disorganized',
            'complaint',
        ]);
    }

    private function authorizeTenantUser(ReviewReportabilityAnalysis $analysis, User $user): void
    {
        if (! $user->tenants()->where('tenant_id', $analysis->tenant_id)->exists() && ! $user->is_admin) {
            throw new AuthorizationException('This reportability analysis belongs to another workspace.');
        }
    }

    private function inputHash(Review $review): string
    {
        return hash('sha256', json_encode([
            'rating' => (int) $review->rating,
            'review_text' => (string) $review->review_text,
            'original_review_text' => (string) $review->original_review_text,
            'original_language' => (string) $review->original_language,
            'owner_answer_present' => filled($review->owner_answer ?? $review->owner_reply_text) || (bool) $review->has_owner_answer || (bool) $review->is_answered,
            'review_url_present' => filled($review->review_url),
            'location_name' => (string) $review->location?->name,
            'topics' => $review->latestAnalysisResult?->topics ?? [],
            'complaint_categories' => $review->latestAnalysisResult?->complaint_categories ?? [],
        ], JSON_THROW_ON_ERROR));
    }

    private function safeFailureReason(Throwable $exception): string
    {
        $message = Str::of($exception->getMessage())
            ->lower()
            ->replaceMatches('/[^a-z0-9_ -]/', '')
            ->replace(' ', '_')
            ->limit(80, '')
            ->toString();

        return filled($message) ? $message : 'reportability_ai_failed';
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordEvent(
        ReviewReportabilityAnalysis $analysis,
        string $eventType,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        ?string $message = null,
        ?User $user = null,
        array $metadata = [],
    ): void {
        ReviewReportabilityEvent::query()->create([
            'review_reportability_analysis_id' => $analysis->id,
            'tenant_id' => $analysis->tenant_id,
            'location_id' => $analysis->location_id,
            'review_id' => $analysis->review_id,
            'user_id' => $user?->id,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'message' => $message,
            'metadata' => $this->safeMetadata($metadata),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function gateRejectedEvidence(Review $review, ?string $proposedCategory, bool $isCustomerDispute): array
    {
        $text = $this->normalizedReviewText($review);

        if ($proposedCategory === 'profanity' && preg_match('/\b(?:fuck|shit|bitch|asshole|cunt|motherfucker|porn|sexually explicit|nude)\b/i', $text) === 0) {
            return ['The review contains strong language but not explicit profanity under Google\'s policy definition. Inspect before reporting.'];
        }

        if ($proposedCategory === 'personal_information') {
            return ['No private personal, financial, or medical data pattern was detected in the visible text.'];
        }

        if ($proposedCategory === 'bullying_or_harassment') {
            return ['No clear personal attack targeting a specific identifiable individual was found in the visible text.'];
        }

        if ($proposedCategory === 'discrimination_or_hate_speech') {
            return ['No harmful identity-based language was found in the visible text.'];
        }

        if ($proposedCategory === 'low_quality_information') {
            if ($isCustomerDispute) {
                return ['Mostly a customer experience dispute. The closest Google category is Not helpful; inspect only if the review contains false, abusive, private, or off-topic content.'];
            }

            return ['Mostly a customer experience complaint. The closest Google category is Not helpful, but Google may reject it unless the content clearly violates policy.'];
        }

        if ($isCustomerDispute) {
            return ['Mostly a customer experience dispute. Google usually does not remove reviews only because the business disputes the experience.'];
        }

        return ['Possible policy signal detected, but the visible text does not clearly match a specific Google report category. Inspect before reporting.'];
    }

    /**
     * @return array<int, string>
     */
    private function notReportableEvidence(Review $review, bool $isCustomerDispute): array
    {
        $text = $this->normalizedReviewText($review);

        if ((int) $review->rating >= 4) {
            return ['Positive or mostly positive review. Reporting is usually not appropriate unless hidden policy-violating content is present.'];
        }

        if ($this->containsNormalComplaint($text) && ! $isCustomerDispute) {
            // Check for specific complaint types
            if (preg_match('/\b(?:food|service|staff|waiter|waitress|manager|rude|cold|slow|disorganized|dirty)\b/i', $text) === 1) {
                return ['Mostly a customer experience complaint about food/service. Google usually does not remove reviews only because the business disputes the experience.'];
            }

            if (preg_match('/\b(?:reservation|booking|wait|line|queue|overbook)\b/i', $text) === 1) {
                return ['Mostly a reservation or wait-time dispute. Inspect only if the review contains false, off-topic, abusive, or private information.'];
            }
        }

        if ($isCustomerDispute) {
            return ['Mostly a customer experience dispute. Google usually does not remove reviews only because the business disputes the experience.'];
        }

        return ['No clear Google policy evidence found. Inspect before reporting or consider a public reply.'];
    }

    private function computeReportChanceScore(
        string $chance,
        int $confidenceScore,
        Review $review,
        bool $isRatingOnly,
        bool $isCustomerDispute,
        bool $gateRejected,
    ): int {
        $text = $this->normalizedReviewText($review);

        // Rating-only low-star
        if ($isRatingOnly && (int) $review->rating <= $this->approvalThresholdForReview($review)) {
            return min(15, max(5, (int) $review->rating * 3));
        }

        // Rating-only reviews with high ratings — never reportable
        if ($isRatingOnly && (int) $review->rating >= 4) {
            return max(1, min(5, (int) $review->rating));
        }

        // Positive/high-rating reviews — score very low
        if ((int) $review->rating >= 4 && ! $gateRejected) {
            return max(1, min(10, (int) $review->rating * 2));
        }

        // Normal service complaints without policy signal
        if ($chance === ReviewReportSuccessChance::VERY_LOW && $isCustomerDispute) {
            return max(15, min(25, 20));
        }

        if ($chance === ReviewReportSuccessChance::VERY_LOW && $this->containsNormalComplaint($text)) {
            return max(10, min(20, 15));
        }

        // Gate rejected: force very low score — the AI suggestion was rejected
        if ($gateRejected) {
            return max(1, min(15, (int) $review->rating * 3));
        }

        // Low chance with gate rejection (no longer reached, kept as safety)
        if ($chance === ReviewReportSuccessChance::LOW && $gateRejected) {
            if ($isCustomerDispute) {
                return max(5, min(15, 10));
            }

            return max(5, min(20, 10));
        }

        // Default: use tier floor + confidence modulation
        return ReviewReportSuccessChance::customerScore($chance, $confidenceScore);
    }

    private function determineBestCategory(Review $review, ?string $category, ?string $proposedCategory, array $gate, bool $gateRejected): string
    {
        // Confirmed category from gate
        if ($category !== null && $gate['passed']) {
            return $category;
        }

        // Gate rejected but analyzer proposed something
        if ($gateRejected && $proposedCategory !== null
            && $proposedCategory !== GoogleReviewReportCategory::LOW_QUALITY_INFORMATION
            && $proposedCategory !== GoogleReviewReportCategory::PERSONAL_INFORMATION
        ) {
            return $proposedCategory;
        }

        // Fall back to text-based heuristic (always returns one of 7)
        $text = $this->normalizedReviewText($review);

        if ($text === '') {
            return GoogleReviewReportCategory::NOT_HELPFUL;
        }

        // Personal information check
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) ($review->review_text ?: $review->original_review_text)) === 1
            || preg_match('/(?:\+?\d[\s().-]*){10,}/', (string) ($review->review_text ?: $review->original_review_text)) === 1
            || preg_match('/\b\d{13,19}\b/', (string) ($review->review_text ?: $review->original_review_text)) === 1) {
            return GoogleReviewReportCategory::PERSONAL_INFORMATION;
        }

        if (preg_match('/\b(?:fuck|shit|bitch|asshole|cunt|motherfucker|porn|sexually explicit|nude|dick|bastard)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::PROFANITY;
        }

        if (preg_match('/\b(?:kill yourself|how to make a bomb|graphic violence|burn down)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::HARMFUL;
        }

        if (preg_match('/\b(?:idiot|moron|loser|worthless|disgusting|stupid|should be fired)\b.{0,50}\b(?:manager|owner|employee|staff|waiter|waitress|doorman)\b|\b(?:manager|owner|employee|staff|waiter|waitress|doorman)\b.{0,50}\b(?:idiot|moron|loser|worthless|disgusting|stupid|should be fired)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::BULLYING_OR_HARASSMENT;
        }

        if (preg_match('/\b(?:go back to your country|racist|homophobic|xenophobic)\b.{0,80}\b(?:hate|inferior|disgusting)\b/i', $text) === 1) {
            return GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH;
        }

        if (preg_match('/\b(?:visit my website|promo code|buy now|advertisement|unrelated rant|wrong business)\b/i', $text) === 1
            || $this->looksRepeated($text)
            || $this->looksGibberish($text)) {
            // Do not classify genuine customer experience reviews as low-quality.
            // Only skip low-quality when the text looks like a real experience (>= 3 distinct
            // meaningful words), not pure repetition spam.
            $distinctMeaningful = count(array_unique(str_word_count($text, 1)));
            if (! ($this->containsNormalComplaint($text) || $this->containsCustomerDispute($text))
                || $distinctMeaningful < 3) {
                return GoogleReviewReportCategory::LOW_QUALITY_INFORMATION;
            }
        }

        return GoogleReviewReportCategory::NOT_HELPFUL;
    }

    private function determineMatchStrength(?string $category, array $gate, bool $gateRejected, bool $isRatingOnly): string
    {
        if ($category !== null && $gate['passed']) {
            return 'strong';
        }

        if ($gateRejected) {
            return 'weak';
        }

        if ($isRatingOnly) {
            return 'very_weak';
        }

        return 'very_weak';
    }

    private function looksGibberish(string $text): bool
    {
        $compact = preg_replace('/[^a-z]/', '', $text) ?? '';

        return (preg_match('/\b(?:asdf|qwerty|gibberish)\b/i', $text) === 1)
            || (strlen($compact) >= 8 && preg_match('/[aeiouy]/', $compact) !== 1);
    }
}
