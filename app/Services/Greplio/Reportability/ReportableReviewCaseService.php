<?php

namespace App\Services\Greplio\Reportability;

use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityEventType;
use App\Constants\ReviewReportStatus;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewReportabilityEvent;
use App\Services\Greplio\ReviewOriginalUrlService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Step 27B — the canonical, customer-facing Reportable Reviews decision.
 *
 * The validated ReportabilityIntelligenceEngine is the classification the
 * Reportable Reviews page reads when the canonical switch is on. The legacy
 * columns on review_reportability_analyses stay exactly as they are for audit
 * and rollback: this service only writes the `vnext_*` projection plus the
 * human report tracking (report_status / manually_reported_at).
 *
 * A review becomes a visible case only when the canonical verdict is
 * STRONG_CASE, POSSIBLE_CASE or NOT_ENOUGH_EVIDENCE — or when a human already
 * reported/tracked it. NOT_REPORTABLE reviews stay in Reviews.
 */
class ReportableReviewCaseService
{
    public const STATE_QUEUED = 'queued';

    public const STATE_READY = 'ready';

    public const STATE_FAILED = 'failed';

    public const VISIBLE_VERDICTS = [
        ReportabilityVerdict::STRONG_CASE,
        ReportabilityVerdict::POSSIBLE_CASE,
    ];

    public const CLOSED_REPORT_STATUSES = [
        ReviewReportStatus::REMOVED,
        ReviewReportStatus::REJECTED_BY_GOOGLE,
        ReviewReportStatus::APPEALED,
        ReviewReportStatus::NO_ACTION,
    ];

    public function __construct(
        private ReportabilityIntelligenceEngine $engine,
        private ReportabilityPolicyPackService $policyPack,
        private ReportabilityContextFingerprint $fingerprint,
        private ReviewOriginalUrlService $reviewOriginalUrl,
        private ReportabilityEligibilityGate $eligibilityGate,
    ) {}

    /**
     * Step 39A re-evaluation: apply the deterministic gate to already-persisted
     * cases. Audit history is preserved — the previous verdict is written to a
     * case event and the case reason is updated; nothing is deleted.
     *
     * @return array{before: int, after: int, removed: array<int, array<string, mixed>>}
     */
    public function reevaluateExistingCases(int $tenantId): array
    {
        $query = ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('decision_engine', 'vnext')
            ->where('vnext_state', self::STATE_READY)
            ->whereIn('vnext_verdict', [ReportabilityVerdict::STRONG_CASE, ReportabilityVerdict::POSSIBLE_CASE, ReportabilityVerdict::NOT_ENOUGH_EVIDENCE]);

        $before = (clone $query)->count();
        $removed = [];

        foreach ($query->get() as $case) {
            $review = Review::query()->find($case->review_id);

            if ($review === null) {
                continue;
            }

            $gate = $this->eligibilityGate->evaluate(
                $case->vnext_policy_category !== null ? (string) $case->vnext_policy_category : null,
                (string) $review->review_text,
                is_array($case->vnext_evidence_from_review) ? $case->vnext_evidence_from_review : [],
            );

            $verdict = $this->eligibilityGate->verdictFor($gate, (string) $case->vnext_verdict);

            if ($verdict === $case->vnext_verdict) {
                continue;
            }

            if (! $this->eligibilityGate->isVisibleCase($gate)) {
                $removed[] = [
                    'case_id' => $case->id,
                    'review_id' => $case->review_id,
                    'policy' => $case->vnext_policy_category,
                    'previous_verdict' => $case->vnext_verdict,
                    'sufficiency' => $gate['sufficiency'],
                    'reason' => $gate['reasons'][0] ?? null,
                ];
            }

            ReviewReportabilityEvent::query()->create([
                'review_reportability_analysis_id' => $case->id,
                'tenant_id' => $case->tenant_id,
                'location_id' => $case->location_id,
                'review_id' => $case->review_id,
                'event_type' => ReviewReportabilityEventType::ANALYZED,
                'from_status' => $case->vnext_verdict,
                'to_status' => $verdict,
                'message' => __('Step 39A evidence gate: :reason', ['reason' => $gate['reasons'][0] ?? '']),
                'metadata' => ['gate' => $gate, 'policy_version' => $gate['policy_version']],
            ]);

            $case->forceFill([
                'vnext_verdict' => $verdict,
                'vnext_missing_evidence' => array_values(array_unique(array_merge(
                    (array) $case->vnext_missing_evidence,
                    $gate['reasons'],
                    $gate['uncertainty'] !== null ? [$gate['uncertainty']] : [],
                ))),
                'metadata' => array_merge((array) $case->metadata, [
                    'assessment' => $gate['assessment'],
                    'gate' => $gate,
                ]),
            ])->save();
        }

        return ['before' => $before, 'after' => $this->scopeVisibleCases(ReviewReportabilityAnalysis::query()->where('tenant_id', $tenantId))->count(), 'removed' => $removed];
    }

    /**
     * The canonical switch. Off = the legacy customer-facing classification and
     * the legacy UI rows, with every vNext result preserved untouched.
     */
    public function enabled(): bool
    {
        return (bool) config('services.greplio.reportability_canonical_enabled', false);
    }

    public function autoAnalyzeEnabled(): bool
    {
        return (bool) config('services.greplio.reportability_auto_analyze_enabled', true);
    }

    /**
     * @return array{version: string, hash: string|null, refreshed_at: string|null, pinned: bool}
     */
    public function policyPackSummary(): array
    {
        $pack = $this->policyPack->pack();

        return [
            'version' => (string) ($pack['version'] ?? 'unknown'),
            'hash' => isset($pack['hash']) ? (string) $pack['hash'] : null,
            'refreshed_at' => $pack['refreshed_at'] ?? null,
            'pinned' => (bool) ($pack['pinned'] ?? false),
        ];
    }

    public function fingerprintFor(Review $review): string
    {
        return $this->fingerprint->for($review, $this->policyPack->pack());
    }

    public function latestAnalysis(Review $review): ?ReportabilityIntelligenceAnalysis
    {
        return ReportabilityIntelligenceAnalysis::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->where('prompt_version', ReportabilityIntelligenceEngine::PROMPT_VERSION)
            ->where('contract_valid', true)
            ->orderByDesc('analyzed_at')
            ->orderByDesc('id')
            ->first();
    }

    public function caseFor(Review $review): ?ReviewReportabilityAnalysis
    {
        return ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->first();
    }

    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function materializeTenant(int $tenantId, ?int $locationId = null): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        $query = ReportabilityIntelligenceAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('prompt_version', ReportabilityIntelligenceEngine::PROMPT_VERSION)
            ->where('contract_valid', true)
            ->orderBy('id');

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        $seen = [];

        foreach ($query->cursor() as $analysis) {
            if (isset($seen[$analysis->review_id])) {
                continue;
            }

            $seen[$analysis->review_id] = true;

            $review = Review::query()->find($analysis->review_id);

            if ($review === null || $review->source_removed_at !== null) {
                $skipped++;

                continue;
            }

            $existing = $this->caseFor($review);
            $this->project($review, $analysis);

            $existing === null ? $created++ : $updated++;
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Analyze one review with the canonical engine and project the result.
     * Idempotent: a matching stored fingerprint skips the provider call.
     */
    public function analyze(Review $review, bool $force = false): ReviewReportabilityAnalysis
    {
        $review->loadMissing(['location', 'latestAnalysisResult']);

        $pack = $this->policyPack->pack();
        $fingerprint = $this->fingerprint->for($review, $pack);
        $stored = $this->latestAnalysis($review);
        $existingCase = $this->caseFor($review);

        /*
         * The materialized corpus (Step 27A.1) carries its fingerprint on the
         * production case row, because the benchmark store was written before
         * the fingerprint column existed. Either source proves the stored answer
         * already covers this exact review, context and policy pack, so an
         * unchanged review never triggers a second paid call.
         */
        $storedFingerprint = $stored?->context_fingerprint ?? $existingCase?->vnext_context_fingerprint;

        if (! $force && $stored !== null && $storedFingerprint === $fingerprint) {
            return $this->project($review, $stored, $fingerprint);
        }

        $result = $this->engine->analyze($review);
        $persisted = $this->latestAnalysis($review);

        if ($persisted !== null) {
            $persisted->forceFill([
                'context_fingerprint' => $fingerprint,
                'policy_pack_version' => $persisted->policy_pack_version ?? ($pack['version'] ?? null),
                'policy_pack_hash' => $persisted->policy_pack_hash ?? ($pack['hash'] ?? null),
            ])->save();
        }

        if (! $result->contractValid || $persisted === null) {
            /*
             * A failed analysis is never a reportable case: the failure is
             * recorded on the production row as retryable and any previous
             * canonical decision stays in place.
             */
            return $this->recordFailure($review, $result->failureReason ?? 'reportability_analysis_failed');
        }

        return $this->project($review, $persisted, $fingerprint);
    }

    /**
     * Project one canonical analysis onto the production row (0 AI calls).
     */
    public function project(
        Review $review,
        ReportabilityIntelligenceAnalysis $analysis,
        ?string $fingerprint = null,
    ): ReviewReportabilityAnalysis {
        $existing = $this->caseFor($review);
        $reportUrl = $this->reviewOriginalUrl->safeUrlForReview($review);

        /*
         * Step 39A — deterministic evidence gate. AI output alone never creates
         * a customer-visible case: the persisted evidence must satisfy the
         * explicit per-category gate, otherwise the case is held as
         * NOT_ENOUGH_EVIDENCE and stays out of the customer queue.
         */
        $gate = $this->eligibilityGate->evaluate(
            $analysis->policy_category !== null ? (string) $analysis->policy_category : null,
            (string) $review->review_text,
            is_array($analysis->evidence_from_review) ? $analysis->evidence_from_review : [],
            // Non-text corroboration is never derived from AI output; callers
            // that hold trusted facts (duplicate contribution, stored
            // affiliation) pass them explicitly.
            [],
        );
        $verdict = $this->eligibilityGate->verdictFor($gate, (string) $analysis->verdict);

        $attributes = [
            'decision_engine' => 'vnext',
            'vnext_state' => self::STATE_READY,
            'vnext_verdict' => $verdict,
            'vnext_policy_category' => $analysis->policy_category,
            'vnext_recommended_action' => (string) $analysis->recommended_action,
            'vnext_plain_reason' => $analysis->plain_reason,
            'vnext_customer_guidance' => $analysis->customer_guidance,
            'vnext_evidence_from_review' => is_array($analysis->evidence_from_review) ? $analysis->evidence_from_review : [],
            'vnext_missing_evidence' => is_array($analysis->missing_evidence) ? $analysis->missing_evidence : [],
            'vnext_sensitive' => (bool) $analysis->sensitive,
            'vnext_prompt_version' => (string) $analysis->prompt_version,
            'vnext_policy_pack_version' => $analysis->policy_pack_version,
            'vnext_policy_pack_hash' => $analysis->policy_pack_hash,
            'vnext_context_fingerprint' => $fingerprint
                ?? $analysis->context_fingerprint
                ?? $this->fingerprint->for($review, $this->policyPack->pack()),
            'vnext_provider' => $analysis->provider,
            'vnext_model' => $analysis->model,
            'vnext_failure_reason' => null,
            'vnext_analyzed_at' => $analysis->analyzed_at ?? now(),
        ];

        /*
         * Step 39A.1 — what is uncertain is part of the customer contract: it is
         * persisted with the case so the drawer can state it plainly.
         */
        $attributes['vnext_missing_evidence'] = array_values(array_unique(array_merge(
            (array) $attributes['vnext_missing_evidence'],
            $gate['reasons'],
            $gate['uncertainty'] !== null ? [$gate['uncertainty']] : [],
        )));
        $attributes['metadata'] = array_merge((array) ($existing?->metadata ?? []), [
            'assessment' => $gate['assessment'],
            'gate' => $gate,
        ]);

        if ($existing === null) {
            return ReviewReportabilityAnalysis::query()->create($attributes + [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'review_analysis_result_id' => data_get($review->latestAnalysisResult, 'id'),
                'rating' => (int) $review->rating,
                'report_url' => $reportUrl,
                'original_review_url_present' => $reportUrl !== null,
            ]);
        }

        $existing->forceFill($attributes);

        /*
         * Only fill the report link when it is still empty: a human decision
         * (reported / dismissed) is never overwritten by a newer analysis.
         */
        if ($existing->report_url === null && $reportUrl !== null) {
            $existing->report_url = $reportUrl;
            $existing->original_review_url_present = true;
        }

        $existing->save();

        return $existing->refresh();
    }

    public function recordQueued(Review $review): ReviewReportabilityAnalysis
    {
        $existing = $this->caseFor($review);

        if ($existing === null) {
            return ReviewReportabilityAnalysis::query()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'rating' => (int) $review->rating,
                'decision_engine' => 'vnext',
                'vnext_state' => self::STATE_QUEUED,
                'vnext_prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            ]);
        }

        if ($existing->vnext_state !== self::STATE_READY) {
            $existing->forceFill([
                'decision_engine' => 'vnext',
                'vnext_state' => self::STATE_QUEUED,
            ])->save();
        }

        return $existing->refresh();
    }

    public function recordFailure(Review $review, string $reason): ReviewReportabilityAnalysis
    {
        $existing = $this->caseFor($review);

        if ($existing === null) {
            return ReviewReportabilityAnalysis::query()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'rating' => (int) $review->rating,
                'decision_engine' => 'vnext',
                'vnext_state' => self::STATE_FAILED,
                'vnext_prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
                'vnext_failure_reason' => mb_substr($reason, 0, 240),
            ]);
        }

        /*
         * A retryable failure keeps the last good canonical decision and only
         * records the state, so nothing silently disappears or turns reportable.
         */
        $existing->forceFill([
            'decision_engine' => 'vnext',
            'vnext_state' => $existing->vnext_state === self::STATE_READY ? self::STATE_READY : self::STATE_FAILED,
            'vnext_failure_reason' => mb_substr($reason, 0, 240),
        ])->save();

        return $existing->refresh();
    }

    /**
     * The customer-visible dataset: canonical cases plus anything a human
     * already reported/tracked. NOT_REPORTABLE rows never appear here.
     */
    public function scopeVisibleCases(Builder $query): Builder
    {
        return $query->where(function (Builder $query): Builder {
            return $query->where(function (Builder $query): Builder {
                return $query->where('decision_engine', 'vnext')
                    ->where('vnext_state', self::STATE_READY)
                    ->whereIn('vnext_verdict', self::VISIBLE_VERDICTS);
            })->orWhere(function (Builder $query): Builder {
                return $query->whereNotNull('manually_reported_at')
                    ->orWhere('report_status', '!=', ReviewReportStatus::NOT_REPORTED);
            });
        });
    }

    public function scopeCaseTab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'reported' => $this->scopeVisibleCases($query)
                ->where('report_status', ReviewReportStatus::REPORTED_MANUALLY),
            'closed' => $this->scopeVisibleCases($query)
                ->whereIn('report_status', self::CLOSED_REPORT_STATUSES),
            'needs_review' => $this->scopeVisibleCases($query)
                ->where('report_status', ReviewReportStatus::NOT_REPORTED),
            default => $this->scopeVisibleCases($query),
        };
    }

    /**
     * Plain-language decision shown to a manager. Never exposes the internal
     * verdict code, provider, model or a confidence score.
     *
     * @return array{
     *     verdict_label: string,
     *     verdict_key: string,
     *     policy_label: string|null,
     *     policy_description: string|null,
     *     reason: string,
     *     guidance: string,
     *     evidence: array<int, string>,
     *     missing_evidence: array<int, string>,
     *     recommendation: string,
     *     recommendation_tone: string,
     *     report_status_label: string,
     *     has_case: bool
     * }
     */
    public function decision(ReviewReportabilityAnalysis $case): array
    {
        $verdict = (string) ($case->vnext_verdict ?? '');
        $category = $case->vnext_policy_category;
        $canonical = $case->decision_engine === 'vnext' && $case->vnext_state === self::STATE_READY;

        return [
            'verdict_label' => $canonical ? self::verdictLabel($verdict) : __('Not a reportability case'),
            'verdict_key' => $canonical ? self::verdictKey($verdict) : 'none',
            'policy_label' => $category !== null ? ReportabilityPolicyCategory::label((string) $category) : null,
            'policy_description' => $category !== null ? ReportabilityPolicyCategory::description((string) $category) : null,
            'reason' => $canonical ? (string) $case->vnext_plain_reason : '',
            'guidance' => $canonical ? (string) $case->vnext_customer_guidance : '',
            'evidence' => $canonical ? (array) ($case->vnext_evidence_from_review ?? []) : [],
            'missing_evidence' => $canonical ? (array) ($case->vnext_missing_evidence ?? []) : [],
            'assessment' => $canonical ? (string) (data_get($case->metadata, 'assessment') ?? self::assessmentLabel($verdict)) : null,
            'uncertainty' => $canonical ? data_get($case->metadata, 'gate.uncertainty') : null,
            'recommendation' => self::recommendationLabel((string) ($case->vnext_recommended_action ?? '')),
            'recommendation_tone' => self::recommendationTone((string) ($case->vnext_recommended_action ?? '')),
            'report_status_label' => ReviewReportStatus::options()[$case->report_status] ?? __('Not reported'),
            'has_case' => $canonical && in_array($verdict, self::VISIBLE_VERDICTS, true),
        ];
    }

    public static function verdictLabel(string $verdict): string
    {
        return match ($verdict) {
            ReportabilityVerdict::STRONG_CASE => __('Worth reporting'),
            ReportabilityVerdict::POSSIBLE_CASE => __('Possible report'),
            ReportabilityVerdict::NOT_ENOUGH_EVIDENCE => __('More evidence needed'),
            default => __('Not reportable'),
        };
    }

    public static function assessmentLabel(string $verdict): string
    {
        return match ($verdict) {
            ReportabilityVerdict::STRONG_CASE => __('Worth reporting'),
            ReportabilityVerdict::POSSIBLE_CASE => __('Possible report'),
            default => __('Not shown'),
        };
    }

    public static function verdictKey(string $verdict): string
    {
        return match ($verdict) {
            ReportabilityVerdict::STRONG_CASE => 'strong',
            ReportabilityVerdict::POSSIBLE_CASE => 'possible',
            ReportabilityVerdict::NOT_ENOUGH_EVIDENCE => 'more_evidence',
            default => 'none',
        };
    }

    public static function recommendationLabel(string $action): string
    {
        return match ($action) {
            ReportabilityAction::REPORT => __('Report'),
            ReportabilityAction::REVIEW_EVIDENCE => __('Review evidence'),
            ReportabilityAction::DO_NOT_REPORT => __('Do not report'),
            default => __('Review evidence'),
        };
    }

    public static function recommendationTone(string $action): string
    {
        return match ($action) {
            ReportabilityAction::REPORT => 'danger',
            ReportabilityAction::REVIEW_EVIDENCE => 'warning',
            default => 'gray',
        };
    }
}
