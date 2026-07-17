<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use App\Services\Greplio\ReviewReplies\OpenAiReviewReplyGenerationException;
use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationInput;
use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationResult;
use App\Services\Greplio\ReviewReplies\ReviewReplyGeneratorResolver;
use App\Services\Greplio\ReviewReplies\V2\ReviewReplyFallbackFactoryV2;
use App\Services\Greplio\ReviewReplies\V2\ReviewReplyStrategyV2;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class ReviewReplyDraftService
{
    /**
     * @var array<string, array<int, string>>
     */
    private array $knownBadLanguagePatterns = [
        'ro' => [
            '/\bcă\s+(?:avut|plecat|întâlnit|intalnit|remarcat|găsit|gasit|semnalat|observat|apreciat|evaluat|menționat|mentionat)\b/ui',
            '/\bcă\s+ne-(?=\s|$)/ui',
            '/\bne-\s*(?:semnalat|evaluat|acordat|vizitat|apreciat)\b/ui',
        ],
    ];

    /** @var array<string, array<int, string>> */
    private array $generatedRepliesByLocation = [];

    private array $generatedRepliesByTenant = [];

    /** @var array<string, array<int, string>> */
    private array $usedRatingOnlyVariantsByPool = [];

    /**
     * @var array<int, string>
     */
    private array $blockedPhrases = [
        'refund',
        'refunds',
        'compensation',
        'we guarantee',
        'guaranteed',
        'liability',
        'liable',
        'fault',
        'risk score',
        'internal risk',
        'artificial intelligence',
    ];

    /**
     * @var array<int, string>
     */
    private array $genericReplyDetailTerms = [
        'experience',
        'feedback',
        'general',
        'overall',
        'review',
        'visit',
        'your experience',
    ];

    public function __construct(
        private BrandVoiceSettingsService $brandVoiceSettingsService,
        private ReviewReplyGeneratorResolver $reviewReplyGeneratorResolver,
        private ReviewReplySeoContextService $reviewReplySeoContextService,
        private AiReplySettingsResolver $aiReplySettingsResolver,
        private ReviewReplyQualityEvaluator $reviewReplyQualityEvaluator,
        private ReviewReplyContextAnalyzer $reviewReplyContextAnalyzer,
        private ReviewReplyLanguageResolver $reviewReplyLanguageResolver,
        private ReviewAspectExtractor $reviewAspectExtractor,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function createDraftForReview(Review $review, array $options = []): ?ReviewReplyDraft
    {
        $force = (bool) ($options['force'] ?? false);
        $review->loadMissing(['latestAnalysisResult', 'tenant']);
        $analysisResult = $review->latestAnalysisResult;

        if ($analysisResult !== null) {
            return $this->createOrUpdateDraftFromAnalysis($analysisResult, $force, $options);
        }

        if ($this->reviewHasOwnerAnswer($review) && ! $force) {
            return null;
        }

        return $this->createOrUpdateDraft($review, null, null, $force, $options);
    }

    /**
     * Generate a local draft for a newly imported review without publishing it.
     *
     * @param  array<string, mixed>  $options
     */
    public function createDraftForImportedReview(Review $review, string $importSource, array $options = []): ?ReviewReplyDraft
    {
        $review->loadMissing(['latestAnalysisResult', 'tenant']);

        if ($this->reviewHasOwnerAnswer($review)) {
            return null;
        }

        $options = array_merge($options, [
            'import_source' => $importSource,
            'generator' => 'central_ai_reply_service',
            'google_api_calls' => 0,
            'allow_reply_not_needed' => true,
        ]);

        if ($review->latestAnalysisResult !== null) {
            return $this->createOrUpdateDraftFromAnalysis($review->latestAnalysisResult, options: $options);
        }

        return $this->createOrUpdateDraft($review, null, null, false, $options);
    }

    /**
     * Generates a safe reply draft preview without writing ReviewReplyDraft or task records.
     *
     * @param  array<string, mixed>  $options
     * @return array{draft_text: string, provider: string, model: ?string, prompt_version: string, fallback_used: bool, ai_attempted: bool, failure_reason: ?string, openai_status: ?int, openai_error_code: ?string, openai_safe_message: ?string, openai_response_shape: ?array<string, mixed>, unsupported_terms: array<int, string>, seo_terms_used: array<int, string>, soft_unsupported_terms: array<int, string>, grounding_warnings: array<int, string>, risk_level: ?string, sentiment: ?string, reply_strategy: string, requires_approval: bool}
     */
    public function previewDraftForReview(Review $review, array $options = []): array
    {
        $review->loadMissing(['latestAnalysisResult', 'tenant']);
        $analysisResult = $review->latestAnalysisResult;

        if ($analysisResult !== null) {
            $analysisResult->loadMissing(['review', 'tenant', 'location']);
            $this->ensureAnalysisResultMatchesReview($analysisResult);
        }

        $brandVoice = $this->brandVoiceSetting($review, $options);
        $aiReplySettings = $this->aiReplySettingsResolver->resolveForReview($review);
        $strategy = $this->replyStrategy($review, $analysisResult);
        $requiresApproval = $this->requiresApproval($review, $analysisResult, $aiReplySettings);
        $generation = $this->generateDraft($review, $analysisResult, $brandVoice, $strategy, $requiresApproval, $options, $aiReplySettings);
        $generationResult = $generation['result'];
        $generationMetadata = $generation['metadata'];

        return [
            'draft_text' => $generation['draft_text'],
            'provider' => $generationResult->provider,
            'model' => $generationResult->model,
            'prompt_version' => $generationResult->promptVersion,
            'v2_strategy' => $generation['v2_strategy']->intent ?? null,
            'v2_enabled' => true,
            'v2_fallback_used' => (bool) ($generation['v2_fallback_used'] ?? false),
            'v2_generation_path' => $generation['v2_generation_path'] ?? null,
            'fallback_used' => (bool) $generationMetadata['fallback_used'],
            'ai_attempted' => (bool) $generationMetadata['ai_attempted'],
            'provider_attempted' => (bool) $generationMetadata['provider_attempted'],
            'provider_succeeded' => (bool) $generationMetadata['provider_succeeded'],
            'failure_reason' => $generationMetadata['failure_reason'],
            'fallback_reason' => $generationMetadata['fallback_reason'],
            'provider_error_type' => $generationMetadata['provider_error_type'],
            'validation_failed_reason' => $generationMetadata['validation_failed_reason'],
            'generation_attempt_count' => $generationMetadata['generation_attempt_count'],
            'openai_status' => $generationMetadata['openai_status'],
            'openai_error_code' => $generationMetadata['openai_error_code'],
            'openai_safe_message' => $generationMetadata['openai_safe_message'],
            'openai_response_shape' => $generationMetadata['openai_response_shape'],
            'provider_exception_class' => $generationMetadata['provider_exception_class'] ?? null,
            'provider_exception_message' => $generationMetadata['provider_exception_message'] ?? null,
            'provider_exception_stage' => $generationMetadata['provider_exception_stage'] ?? null,
            'unsupported_terms' => $generationMetadata['unsupported_terms'],
            'seo_terms_used' => $generationMetadata['seo_terms_used'],
            'soft_unsupported_terms' => $generationMetadata['soft_unsupported_terms'],
            'grounding_warnings' => $generationMetadata['grounding_warnings'],
            'risk_level' => $analysisResult?->risk_level,
            'sentiment' => $analysisResult?->sentiment ?? $review->sentiment,
            'reply_strategy' => $strategy,
            'requires_approval' => $requiresApproval,
            'generation_source' => $generationMetadata['generation_source'],
            'local_variant_used' => $generationMetadata['local_variant_used'],
            'provider_rejected_reason' => $generationMetadata['provider_rejected_reason'],
            'first_provider_rejected_reason' => $generationMetadata['first_provider_rejected_reason'] ?? null,
            'final_selection_reason' => $generationMetadata['final_selection_reason'],
            'review_aspects_present' => $generationMetadata['review_aspects_present'],
            'review_aspects_available_labels' => $generationMetadata['review_aspects_available_labels'],
            'review_aspects_used' => $generationMetadata['review_aspects_used'],
            'review_aspects_used_labels' => $generationMetadata['review_aspects_used_labels'],
            'prompt_included_review_aspects' => $generationMetadata['prompt_included_review_aspects'],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function createOrUpdateDraftFromAnalysis(ReviewAnalysisResult $analysisResult, bool $force = false, array $options = []): ?ReviewReplyDraft
    {
        $analysisResult->loadMissing(['review', 'tenant', 'location']);
        $review = $analysisResult->review;

        $this->ensureAnalysisResultMatchesReview($analysisResult);

        if ($this->reviewHasOwnerAnswer($review) && ! $force) {
            return null;
        }

        $riskAlert = ReviewRiskAlert::query()
            ->where('tenant_id', $analysisResult->tenant_id)
            ->where('review_id', $analysisResult->review_id)
            ->where('review_analysis_result_id', $analysisResult->id)
            ->latest('detected_at')
            ->latest('id')
            ->first();

        return $this->createOrUpdateDraft($review, $analysisResult, $riskAlert, $force, $options);
    }

    /**
     * @throws AuthorizationException
     */
    public function approve(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);
        $fromStatus = $draft->status;

        $draft->update([
            'status' => ReviewReplyDraftStatus::APPROVED,
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
        ]);

        $this->recordDraftEvent($draft->refresh(), ReviewReplyDraftEventType::DRAFT_APPROVED, $fromStatus, ReviewReplyDraftStatus::APPROVED, 'Draft approved.', $user);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function reject(ReviewReplyDraft $draft, User $user, Tenant $tenant, ?string $reason = null): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);
        $fromStatus = $draft->status;

        $draft->update([
            'status' => ReviewReplyDraftStatus::REJECTED,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
        ]);

        $this->recordDraftEvent($draft->refresh(), ReviewReplyDraftEventType::DRAFT_REJECTED, $fromStatus, ReviewReplyDraftStatus::REJECTED, 'Draft rejected.', $user);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function resetRejectedToDraft(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        if ($draft->status !== ReviewReplyDraftStatus::REJECTED) {
            return $draft->refresh();
        }

        $draft->update([
            'status' => ReviewReplyDraftStatus::DRAFT,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function markNeedsApproval(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function markNeedsChanges(ReviewReplyDraft $draft, User $user, Tenant $tenant, ?string $reason = null): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);
        $fromStatus = $draft->status;

        $draft->update([
            'status' => ReviewReplyDraftStatus::NEEDS_CHANGES,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
        ]);

        $this->recordDraftEvent($draft->refresh(), ReviewReplyDraftEventType::DRAFT_NEEDS_CHANGES, $fromStatus, ReviewReplyDraftStatus::NEEDS_CHANGES, 'Draft marked as needing changes.', $user);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function archive(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'status' => ReviewReplyDraftStatus::ARCHIVED,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function updateDraftText(ReviewReplyDraft $draft, User $user, Tenant $tenant, string $draftText): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);
        $draft = $draft->fresh() ?? $draft;

        if ($draft->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            throw new InvalidArgumentException('Published drafts cannot be edited.');
        }

        $fromStatus = $draft->status;
        $metadata = $draft->metadata ?? [];
        $metadata['generation_source'] = 'manual';
        $metadata['manually_edited'] = true;

        $draft->update([
            'draft_text' => $this->sanitize($draftText, null),
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
            'metadata' => $metadata,
        ]);

        $this->recordDraftEvent($draft->refresh(), ReviewReplyDraftEventType::DRAFT_EDITED, $fromStatus, ReviewReplyDraftStatus::PENDING_REVIEW, 'Draft text updated.', $user);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function regenerate(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);
        $draft = $draft->fresh() ?? $draft;

        if ($draft->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            throw new InvalidArgumentException('Published drafts cannot be regenerated.');
        }

        $draft->loadMissing(['analysisResult', 'review']);

        if ($draft->analysisResult !== null) {
            return $this->createOrUpdateDraftFromAnalysis($draft->analysisResult, force: true) ?? $draft->refresh();
        }

        return $this->createDraftForReview($draft->review, ['force' => true]) ?? $draft->refresh();
    }

    public function shouldRegenerateLowQualityDraft(ReviewReplyDraft $draft): bool
    {
        $draft->loadMissing(['review.location', 'events']);

        if ($draft->review === null || $draft->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            return false;
        }

        if ($draft->events->contains(fn (ReviewReplyDraftEvent $event): bool => $event->event_type === ReviewReplyDraftEventType::DRAFT_EDITED)) {
            return false;
        }

        $draftText = mb_strtolower(trim((string) $draft->draft_text));

        if ($draftText === '') {
            return true;
        }

        foreach ([
            'thank you for the kind review',
            "we're glad you enjoyed your experience",
            'we are glad you enjoyed your experience',
            'we are sorry the experience affected your visit',
            'the general',
            'needs approval',
            'your experience',
            'affected your visit',
        ] as $pattern) {
            if (str_contains($draftText, $pattern)) {
                return true;
            }
        }

        if (($draft->metadata['unsupported_terms'] ?? []) !== []) {
            return true;
        }

        if ($this->hasDiacriticsPreservationIssue($draft->draft_text, $this->basicPreserveTerms($draft->review))) {
            return true;
        }

        $qualityEvaluation = $this->qualityEvaluationForDraft($draft);

        if ($qualityEvaluation !== null && ! $qualityEvaluation->passed) {
            return true;
        }

        return $this->isNearDuplicateForTenantLanguage($draft->draft_text, $draft->review);
    }

    public function qualityEvaluationForDraft(ReviewReplyDraft $draft): ?ReviewReplyQualityEvaluation
    {
        $draft->loadMissing(['review.location', 'analysisResult', 'review.tenant']);

        if ($draft->review === null) {
            return null;
        }

        return $this->evaluateReplyQuality(
            review: $draft->review,
            analysisResult: $draft->analysisResult,
            draftText: (string) $draft->draft_text,
        );
    }

    public function evaluateReplyQuality(Review $review, ?ReviewAnalysisResult $analysisResult, string $draftText): ReviewReplyQualityEvaluation
    {
        $review->loadMissing(['tenant', 'location']);
        $brandVoice = $this->brandVoiceSetting($review, []);
        $aiReplySettings = $this->aiReplySettingsResolver->resolveForReview($review);
        $input = $this->generationInput(
            review: $review,
            analysisResult: $analysisResult,
            brandVoice: $brandVoice,
            strategy: $this->replyStrategy($review, $analysisResult),
            requiresApproval: $this->requiresApproval($review, $analysisResult, $aiReplySettings),
            aiReplySettings: $aiReplySettings,
        );
        $groundingDiagnostics = $this->groundingDiagnostics($draftText, $input);

        return $this->qualityEvaluation($draftText, $review, $input, $groundingDiagnostics);
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeDraftForTenant(ReviewReplyDraft $draft, User $user, Tenant $tenant): void
    {
        $draft->loadMissing('review');

        if (
            $draft->tenant_id !== $tenant->id
            || $draft->location_id !== $draft->review->location_id
            || $draft->tenant_id !== $draft->review->tenant_id
            || ! $user->canAccessTenant($tenant)
        ) {
            throw new AuthorizationException('You are not authorized to manage this review reply draft.');
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordDraftEvent(ReviewReplyDraft $draft, string $eventType, ?string $fromStatus, ?string $toStatus, ?string $message = null, ?User $user = null, array $metadata = []): void
    {
        ReviewReplyDraftEvent::query()->create([
            'tenant_id' => $draft->tenant_id,
            'location_id' => $draft->location_id,
            'review_reply_draft_id' => $draft->id,
            'review_id' => $draft->review_id,
            'user_id' => $user?->id,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'message' => $message,
            'metadata' => array_merge([
                'source' => 'review_reply_draft_service',
            ], $metadata),
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function createOrUpdateDraft(Review $review, ?ReviewAnalysisResult $analysisResult, ?ReviewRiskAlert $riskAlert, bool $force, array $options): ?ReviewReplyDraft
    {
        $review->loadMissing('tenant');
        $brandVoice = $this->brandVoiceSetting($review, $options);
        $aiReplySettings = $this->aiReplySettingsResolver->resolveForReview($review);
        $strategy = $this->replyStrategy($review, $analysisResult);
        $requiresApproval = $this->requiresApproval($review, $analysisResult, $aiReplySettings);
        $status = $this->draftStatus($review, $analysisResult, $aiReplySettings);
        $lock = Cache::lock('greplio:review-reply-drafts:review:'.$review->id, 60);

        if (! $lock->get()) {
            return $this->existingDraftForReview($review);
        }

        try {
            $draft = $this->existingDraftForReview($review);

            if ($draft !== null && $draft->status === ReviewReplyDraftStatus::APPROVED && ! $force) {
                return $draft;
            }

            if ($draft !== null && $analysisResult !== null && $draft->review_analysis_result_id === $analysisResult->id && ! $force) {
                return $draft;
            }

            if ($draft !== null && $analysisResult === null && ! $force) {
                return $draft;
            }

            $generation = $this->generateDraft($review, $analysisResult, $brandVoice, $strategy, $requiresApproval, $options, $aiReplySettings);
            $generationResult = $generation['result'];
            $requiresHumanEscalation = (bool) $generation['metadata']['requires_human_escalation'];

            $attributes = [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'review_analysis_result_id' => $analysisResult?->id,
                'review_risk_alert_id' => $riskAlert?->id,
                'status' => $status,
                'draft_text' => $generation['draft_text'],
                'generator_slug' => $generationResult->provider,
                'source' => $generationResult->provider,
                'tone' => $brandVoice?->tone,
                'language' => $generation['metadata']['expected_language'] ?? $analysisResult?->detected_language ?? $review->original_language,
                'risk_level' => $analysisResult?->risk_level,
                'sentiment' => $analysisResult?->sentiment ?? $review->sentiment,
                'reply_strategy' => $strategy,
                'requires_approval' => $requiresApproval,
                'requires_human_escalation' => $requiresHumanEscalation,
                'escalation_reason' => $generation['metadata']['escalation_reason'],
                'escalation_detected_at' => $requiresHumanEscalation ? now() : null,
                'escalation_source' => $requiresHumanEscalation ? 'rule_check' : null,
                'approved_by_user_id' => null,
                'approved_at' => null,
                'rejected_by_user_id' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'publish_status' => ReviewReplyPublishStatus::NOT_READY,
                'approved_for_publish_at' => null,
                'approved_for_publish_by' => null,
                'publish_blocked_reason' => null,
                'published_at' => null,
                'published_by' => null,
                'external_publish_reference' => null,
                'publish_metadata' => null,
                'metadata' => $this->metadata($review, $analysisResult, $brandVoice, $riskAlert, $generationResult, $generation['metadata'], $aiReplySettings, $options),
            ];

            if ($draft === null) {
                $draft = ReviewReplyDraft::query()->create($attributes);
                $this->recordDraftEvent($draft->refresh(), ReviewReplyDraftEventType::DRAFT_CREATED, null, $draft->status, 'Draft created.');
            } else {
                $fromStatus = $draft->status;
                $previousDraftText = $draft->draft_text;
                $previousGenerationSource = $draft->resolvedGenerationSource();

                if (
                    (bool) ($options['preserve_published_state'] ?? false)
                    && (
                        $draft->publish_status === ReviewReplyPublishStatus::PUBLISHED
                        || $draft->published_at !== null
                        || filled($draft->external_publish_reference)
                    )
                ) {
                    foreach ([
                        'publish_status',
                        'approved_for_publish_at',
                        'approved_for_publish_by',
                        'publish_blocked_reason',
                        'published_at',
                        'published_by',
                        'external_publish_reference',
                        'publish_metadata',
                    ] as $field) {
                        $attributes[$field] = $draft->{$field};
                    }
                }

                $draft->update($attributes);
                $this->recordDraftEvent($draft->refresh(), ReviewReplyDraftEventType::DRAFT_REGENERATED, $fromStatus, $draft->status, 'Draft regenerated.', metadata: [
                    'previous_draft_text' => $previousDraftText,
                    'new_draft_text' => $draft->draft_text,
                    'previous_generation_source' => $previousGenerationSource,
                    'new_generation_source' => $draft->resolvedGenerationSource(),
                ]);
            }

            $this->createOrUpdateTask($draft->refresh(), $analysisResult);

            return $draft->refresh();
        } finally {
            $lock->release();
        }
    }

    private function existingDraftForReview(Review $review): ?ReviewReplyDraft
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function brandVoiceSetting(Review $review, array $options): ?BrandVoiceSetting
    {
        if (($options['brand_voice_setting'] ?? null) instanceof BrandVoiceSetting) {
            return $options['brand_voice_setting'];
        }

        if (($options['tenant'] ?? null) instanceof Tenant) {
            return $this->brandVoiceSettingsService->settingForTenant($options['tenant']);
        }

        return $review->tenant === null ? null : $this->brandVoiceSettingsService->settingForTenant($review->tenant);
    }

    private function replyStrategy(Review $review, ?ReviewAnalysisResult $analysisResult): string
    {
        if ($this->reviewHasOwnerAnswer($review)) {
            return 'acknowledge_owner_replied';
        }

        if (in_array($analysisResult?->risk_level, ['high', 'critical'], true)) {
            return 'deescalate_risk';
        }

        if ($analysisResult !== null && ($analysisResult->sentiment === 'negative' || in_array($analysisResult->risk_level, ['medium'], true))) {
            return 'address_complaint';
        }

        if (($analysisResult?->sentiment ?? $review->sentiment) === 'positive' || (int) $review->rating >= 4) {
            return 'thank_positive';
        }

        return $analysisResult?->reply_needed ? 'invite_follow_up' : 'no_reply_needed';
    }

    private function requiresApproval(Review $review, ?ReviewAnalysisResult $analysisResult, AiReplyResolvedSettings $aiReplySettings): bool
    {
        if (in_array($analysisResult?->risk_level, ['medium', 'high', 'critical'], true)) {
            return true;
        }

        if ($aiReplySettings->requireApprovalForRatingLte !== null && (int) $review->rating <= $aiReplySettings->requireApprovalForRatingLte) {
            return true;
        }

        return true;
    }

    private function draftStatus(Review $review, ?ReviewAnalysisResult $analysisResult, AiReplyResolvedSettings $aiReplySettings): string
    {
        if (
            in_array($analysisResult?->risk_level, ['medium', 'high', 'critical'], true)
            || (
                $aiReplySettings->requireApprovalForRatingLte !== null
                && (int) $review->rating <= $aiReplySettings->requireApprovalForRatingLte
            )
        ) {
            return ReviewReplyDraftStatus::NEEDS_APPROVAL;
        }

        return ReviewReplyDraftStatus::PENDING_REVIEW;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{draft_text: string, result: ReviewReplyGenerationResult, metadata: array<string, mixed>}
     */
    private function generateDraft(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, string $strategy, bool $requiresApproval, array $options, AiReplyResolvedSettings $aiReplySettings): array
    {
        $input = $this->generationInput($review, $analysisResult, $brandVoice, $strategy, $requiresApproval, $aiReplySettings);

        $v2Strategy = ReviewReplyStrategyV2::fromReview(
            review: $review,
            analysisResult: $analysisResult,
            reviewTextHighlightsPositive: $input->reviewTextHighlights['positive'] ?? [],
            reviewTextHighlightsImprovement: $input->reviewTextHighlights['improvement'] ?? [],
            reviewAspects: $input->reviewAspects,
            hasThirdPartyOrViral: $input->requiresHumanEscalation,
        );

        $isRatingOnlyDeterministic = $input->isRatingOnly && ! (bool) config('services.greplio.ai_rating_only_enabled', false);

        $preflightFailureReason = $this->aiPreflightFailureReason($input, $aiReplySettings, $options);
        $provider = $this->resolveGenerator($options, $aiReplySettings, $preflightFailureReason);
        $providerAttempted = $preflightFailureReason === null && ! $isRatingOnlyDeterministic;
        $aiAttempted = $providerAttempted;
        $providerSucceeded = false;
        $languageQualityRetryUsed = false;
        $ratingOnlySafetyRetryUsed = false;
        $ratingOnlyRepetitionRetryUsed = false;
        $ratingOnlyLocalVariantUsed = false;
        $v2FallbackUsed = false;
        $v2GenerationPath = $isRatingOnlyDeterministic ? 'deterministic_rating_only' : 'openai';
        $providerRejectedReason = null;
        $firstProviderRejectedReason = null;
        $finalSelectionReason = $isRatingOnlyDeterministic ? 'deterministic_rating_only_v2' : 'provider_generated';
        $languageQualityFlags = $this->emptyLanguageQualityFlags();
        $qualityRetrySucceeded = false;
        $failureDiagnostics = $this->safeFailureDiagnostics(null);

        if ($preflightFailureReason !== null && ! $isRatingOnlyDeterministic) {
            $failureDiagnostics['failure_reason'] = $preflightFailureReason;
            $failureDiagnostics['openai_safe_message'] = match ($preflightFailureReason) {
                'missing_model' => 'OpenAI reply model is not configured for the resolved AI reply settings.',
                'openai_not_configured' => 'OpenAI reply provider is not configured for the resolved AI reply settings.',
                'provider_disabled_by_option' => 'AI provider calls were disabled by command option.',
                'provider_disabled' => 'AI reply generation is disabled.',
                default => null,
            };
        }

        if ($isRatingOnlyDeterministic) {
            $fallbackFactory = app(ReviewReplyFallbackFactoryV2::class);
            $language = $input->language ?? $input->originalLanguage ?? 'en';
            $contactEmail = $aiReplySettings->offlineResolutionEnabled ? $aiReplySettings->replyContactEmail : null;
            $contactPhone = null;
            $contactLabel = $aiReplySettings->replyContactLabel;

            $draftText = $fallbackFactory->build($v2Strategy, $language, $contactEmail, $contactPhone, $contactLabel);
            $v2FallbackUsed = true;
            $v2GenerationPath = 'deterministic_rating_only';

            $result = new ReviewReplyGenerationResult(
                draftText: $draftText,
                provider: 'greplio_v2',
                model: null,
                promptVersion: 'v2-deterministic',
                safetyFlags: ['manual_approval_required'],
                metadata: ['max_output_tokens' => null, 'attempts' => 1],
            );
        } else {
            try {
                if ($preflightFailureReason !== null) {
                    throw new OpenAiReviewReplyGenerationException(
                        fallbackReason: $preflightFailureReason,
                        safeMessage: $failureDiagnostics['openai_safe_message'],
                    );
                }

                $result = $provider->generate($input);
                $draftText = $this->sanitize($result->draftText, $brandVoice, $aiReplySettings);
                $safetyFailure = $this->minimalSafetyFailure($draftText, $input);

                if ($safetyFailure !== null) {
                    $providerRejectedReason = $safetyFailure;
                    $firstProviderRejectedReason = $safetyFailure;

                    if ($input->isRatingOnly && $this->isRatingOnlyRetryableSafetyFailure($safetyFailure)) {
                        $ratingOnlySafetyRetryUsed = true;
                        $correctionInput = $input->withRewriteInstruction(
                            $this->ratingOnlySafetyCorrectionInstruction($input),
                            2,
                        );
                        $result = $provider->generate($correctionInput);
                        $draftText = $this->sanitize($result->draftText, $brandVoice, $aiReplySettings);
                        $safetyFailure = $this->minimalSafetyFailure($draftText, $input);

                        if ($safetyFailure !== null) {
                            throw new OpenAiReviewReplyGenerationException(
                                fallbackReason: $safetyFailure,
                                safeMessage: 'AI rating-only correction retry failed the safety check.',
                            );
                        }

                        $languageQualityFlags = $this->languageQualityFlags($draftText, $input);

                        if (in_array(true, $languageQualityFlags, true)) {
                            throw new OpenAiReviewReplyGenerationException(
                                fallbackReason: 'openai_rating_only_quality_retry_language_failed',
                                safeMessage: 'AI rating-only correction retry failed language quality.',
                            );
                        }

                        $qualityRetrySucceeded = true;
                        $finalSelectionReason = 'provider_generated_after_quality_retry';
                    } else {
                        throw new OpenAiReviewReplyGenerationException(
                            fallbackReason: $safetyFailure,
                            safeMessage: 'AI returned text that failed the final safety check.',
                        );
                    }
                }

                $languageQualityFlags = $this->languageQualityFlags($draftText, $input);

                if (in_array(true, $languageQualityFlags, true)) {
                    $providerRejectedReason = 'language_quality';
                    $languageQualityRetryUsed = true;
                    $correctionInput = $input->withRewriteInstruction(
                        $this->languageQualityCorrectionInstruction($input, $draftText),
                        2,
                    );
                    $result = $provider->generate($correctionInput);
                    $draftText = $this->sanitize($result->draftText, $brandVoice, $aiReplySettings);
                    $safetyFailure = $this->minimalSafetyFailure($draftText, $input);
                    $correctedLanguageQualityFlags = $this->languageQualityFlags($draftText, $input);

                    if ($safetyFailure !== null || in_array(true, $correctedLanguageQualityFlags, true)) {
                        throw new OpenAiReviewReplyGenerationException(
                            fallbackReason: $safetyFailure ?? 'reply_language_mismatch',
                            safeMessage: 'AI correction failed the final language quality check.',
                        );
                    }

                    $qualityRetrySucceeded = true;
                    $finalSelectionReason = 'provider_correction_after_quality_check';
                }

                if ($input->isRatingOnly && $this->isNearDuplicateForTenantLanguage($draftText, $review)) {
                    $providerRejectedReason = 'rating_only_duplicate';
                    $ratingOnlyRepetitionRetryUsed = true;
                    $forbiddenRecentReplies = $this->forbiddenRecentReplies($review);
                    $result = $provider->generate($input->withRewriteInstruction(
                        "Rewrite this rating-only reply with the same meaning in {$input->language}, but use different wording. Keep it short and natural. Do not invent details. forbidden_recent_replies: ".json_encode($forbiddenRecentReplies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        $languageQualityRetryUsed ? 3 : 2,
                    ));
                    $draftText = $this->sanitize($result->draftText, $brandVoice, $aiReplySettings);
                    $safetyFailure = $this->minimalSafetyFailure($draftText, $input);
                    $correctedLanguageQualityFlags = $this->languageQualityFlags($draftText, $input);

                    if ($safetyFailure !== null || in_array(true, $correctedLanguageQualityFlags, true)) {
                        throw new OpenAiReviewReplyGenerationException(
                            fallbackReason: $safetyFailure ?? 'openai_rating_only_rewrite_failed',
                            safeMessage: 'AI rating-only rewrite failed the final quality check.',
                        );
                    }

                    if ($this->isNearDuplicateForTenantLanguage($draftText, $review)) {
                        $ratingOnlyLocalVariantUsed = true;
                        $draftText = $this->ratingOnlyFallbackVariant($input);
                        $finalSelectionReason = 'local_variant_selected_after_duplicate';
                        $result = new ReviewReplyGenerationResult(
                            draftText: $draftText,
                            provider: 'rule_based_v1',
                            model: null,
                            promptVersion: (string) ($input->aiPromptVersion ?: 'simple-v1'),
                            safetyFlags: ['requires_manual_approval'],
                            metadata: ['max_output_tokens' => null, 'attempts' => 1],
                        );
                    } else {
                        $qualityRetrySucceeded = true;
                        $finalSelectionReason = 'provider_rewrite_after_duplicate';
                    }
                }

                $providerSucceeded = $result->provider !== 'rule_based_v1';
            } catch (Throwable $exception) {
                $failureDiagnostics = $this->safeFailureDiagnostics($exception);

                Log::warning('Review reply generator failed; using local fallback draft.', [
                    'provider' => $provider->providerSlug(),
                    'tenant_id' => $input->tenantId,
                    'location_id' => $input->locationId,
                    'review_id' => $input->reviewId,
                    'risk_level' => $input->riskLevel,
                    'failure_reason' => $failureDiagnostics['failure_reason'],
                    'openai_status' => $failureDiagnostics['openai_status'],
                    'openai_error_code' => $failureDiagnostics['openai_error_code'],
                    'openai_error_type' => $failureDiagnostics['openai_error_type'],
                    'openai_safe_message' => $failureDiagnostics['openai_safe_message'],
                    'openai_response_shape' => $failureDiagnostics['openai_response_shape'],
                    'openai_retry_after' => $failureDiagnostics['openai_retry_after'],
                    'openai_retryable' => $failureDiagnostics['openai_retryable'],
                    'openai_message_classification' => $failureDiagnostics['openai_message_classification'],
                    'openai_attempts' => $failureDiagnostics['openai_attempts'],
                ]);

                if ($input->isRatingOnly) {
                    $ratingOnlyLocalVariantUsed = true;
                    $draftText = $this->ratingOnlyFallbackVariant($input);
                    $finalSelectionReason = $ratingOnlyRepetitionRetryUsed
                        ? 'local_fallback_selected_after_retry_failure'
                        : ($ratingOnlySafetyRetryUsed ? 'local_fallback_selected_after_safety_retry_failure' : 'local_fallback_selected_after_provider_failure');
                } else {
                    $draftText = $this->safeSimpleFallbackDraft($input);
                    $finalSelectionReason = 'local_fallback_selected_after_provider_failure';
                }
                $result = new ReviewReplyGenerationResult(
                    draftText: $draftText,
                    provider: 'rule_based_v1',
                    model: null,
                    promptVersion: (string) ($input->aiPromptVersion ?: 'simple-v1'),
                    safetyFlags: ['requires_manual_approval'],
                    metadata: ['max_output_tokens' => null, 'attempts' => 1],
                );
            }
        } // End of if ($isRatingOnlyDeterministic) / else block

        // Enforce retry invariants: if source is fallback/not provider_succeeded, quality_retry_succeeded must be false
        if ($v2FallbackUsed || ! $providerSucceeded) {
            $qualityRetrySucceeded = false;
        }

        $fallbackUsed = ! $providerSucceeded;
        $this->rememberGeneratedReply($review, $draftText);

        return [
            'draft_text' => $draftText,
            'v2_strategy' => $v2Strategy,
            'v2_fallback_used' => $v2FallbackUsed,
            'v2_generation_path' => $v2GenerationPath,
            'result' => $result,
            'metadata' => [
                'ai_attempted' => $aiAttempted,
                'provider_attempted' => $providerAttempted,
                'provider_succeeded' => $providerSucceeded,
                'ai_failed' => false,
                'fallback_used' => $fallbackUsed,
                'generation_source' => $providerSucceeded ? 'ai' : 'fallback',
                'v2_enabled' => true,
                'v2_strategy' => $v2Strategy->intent,
                'v2_fallback_used' => $v2FallbackUsed,
                'v2_generation_path' => $v2GenerationPath,
                'failure_reason' => null,
                'fallback_reason' => $ratingOnlyLocalVariantUsed
                    ? ($failureDiagnostics['failure_reason']
                        ?: ($ratingOnlyRepetitionRetryUsed ? 'rating_only_repetition_after_retry' : 'rating_only_safe_variant'))
                    : ($fallbackUsed ? $failureDiagnostics['failure_reason'] : null),
                'local_variant_used' => $ratingOnlyLocalVariantUsed,
                'provider_rejected_reason' => $providerRejectedReason,
                'first_provider_rejected_reason' => $firstProviderRejectedReason,
                'final_selection_reason' => $finalSelectionReason,
                'validation_failed_reason' => null,
                'provider_error_type' => $failureDiagnostics['openai_error_type'],
                'generation_attempt_count' => $ratingOnlyRepetitionRetryUsed
                    ? ($languageQualityRetryUsed ? 3 : 2)
                    : ($languageQualityRetryUsed
                        ? 2
                        : ($ratingOnlySafetyRetryUsed
                            ? 2
                            : max(1, (int) ($result->metadata['attempts'] ?? $failureDiagnostics['openai_attempts'] ?? 1)))
                    ),
                'openai_status' => $failureDiagnostics['openai_status'],
                'openai_error_code' => $failureDiagnostics['openai_error_code'],
                'openai_error_type' => $failureDiagnostics['openai_error_type'],
                'openai_safe_message' => $failureDiagnostics['openai_safe_message'],
                'openai_response_shape' => $failureDiagnostics['openai_response_shape'],
                'openai_retry_after' => $failureDiagnostics['openai_retry_after'],
                'openai_retryable' => $failureDiagnostics['openai_retryable'],
                'openai_message_classification' => $failureDiagnostics['openai_message_classification'],
                'openai_attempts' => $failureDiagnostics['openai_attempts'],
                'provider_exception_class' => $failureDiagnostics['provider_exception_class'],
                'provider_exception_message' => $failureDiagnostics['provider_exception_message'],
                'provider_exception_stage' => $failureDiagnostics['provider_exception_stage'],
                'unsupported_terms' => [],
                'seo_terms_used' => [],
                'soft_unsupported_terms' => [],
                'grounding_warnings' => [],
                'ai_reply_settings' => $aiReplySettings->safeMetadata(),
                'quality_retry_used' => false,
                'quality_evaluation' => null,
                'language_quality_retry_used' => $languageQualityRetryUsed,
                'quality_retry_attempted' => $languageQualityRetryUsed || $ratingOnlySafetyRetryUsed,
                'quality_retry_succeeded' => $qualityRetrySucceeded || ($ratingOnlySafetyRetryUsed && $providerSucceeded),
                ...$languageQualityFlags,
                'expected_language' => $input->language,
                'reply_language' => $input->language,
                'detected_reply_language' => $this->reviewReplyLanguageResolver->detectDominantLanguage($draftText),
                'expected_reply_language' => $input->language,
                'language_source' => $input->replyLanguageSource,
                'language_conflict_detected' => $languageQualityRetryUsed || in_array(true, $languageQualityFlags, true),
                'language_retry_attempted' => $languageQualityRetryUsed,
                'language_retry_succeeded' => $qualityRetrySucceeded,
                'reply_language_source' => $input->replyLanguageSource,
                'language_metadata_conflict' => $input->languageMetadataConflict,
                'provider_original_language_without_original_text' => $input->providerOriginalLanguageWithoutOriginalText,
                'text_used_for_reply' => $input->textUsedForReply,
                'requires_human_escalation' => $input->requiresHumanEscalation,
                'escalation_reason' => $input->escalationReason,
                'brand_voice_applied' => $brandVoice !== null,
                'forbidden_phrase_detected' => collect($input->forbiddenPhrases)->contains(
                    fn (string $phrase): bool => $phrase !== '' && str_contains(Str::lower($draftText), Str::lower($phrase)),
                ),
                'recent_reply_history_count' => count($input->recentReplyHistory),
                'review_aspects_present' => $input->reviewAspects !== [],
                'review_aspects_available_labels' => array_column($input->reviewAspects, 'label'),
                'review_aspects_used' => $this->reviewAspectLabelsUsed($draftText, $input->reviewAspects) !== [],
                'review_aspects_used_labels' => $this->reviewAspectLabelsUsed($draftText, $input->reviewAspects),
                'prompt_included_review_aspects' => $providerAttempted && $input->reviewAspects !== [],
                'review_text_positive_highlights' => $input->reviewTextHighlights['positive'] ?? [],
                'review_text_improvement_highlights' => $input->reviewTextHighlights['improvement'] ?? [],
                'prompt_included_review_text_highlights' => $providerAttempted && (($input->reviewTextHighlights['positive'] ?? []) !== [] || ($input->reviewTextHighlights['improvement'] ?? []) !== []),
                'review_text_highlights_used' => false,
            ],
        ];
    }

    private function minimalSafetyFailure(string $draftText, ReviewReplyGenerationInput $input): ?string
    {
        if (trim($draftText) === '') {
            return 'openai_empty_response';
        }

        if (preg_match('/\b(change|edit|remove|delete|take down)\b.{0,35}\b(review|rating)\b/i', $draftText) === 1) {
            return 'openai_asks_to_change_review';
        }

        if (preg_match('/\b(refund|discount|voucher|coupon|free (?:meal|drink|service)|compensation|gift card)\b/i', $draftText) === 1) {
            return 'openai_offers_compensation';
        }

        if (preg_match('/\b(kill yourself|idiot|stupid|moron|fuck|shit)\b/i', $draftText) === 1) {
            return 'openai_unsafe_response';
        }

        if ($input->isRatingOnly && $this->ratingOnlyReplyInventsDetails($draftText, $input)) {
            return 'openai_rating_only_invented_details';
        }

        if ($input->isRatingOnly && $this->ratingOnlyReplyIgnoresSafeAspects($draftText, $input)) {
            return 'openai_rating_only_ignored_safe_aspects';
        }

        if ($this->replyRepeatsThirdPartyName($draftText, $input)) {
            return 'openai_repeats_third_party_name';
        }

        if ($this->replyHasThirdPartyPerspectiveMismatch($draftText, $input)) {
            return 'openai_third_party_perspective_mismatch';
        }

        if ($input->isRatingOnly && filled($input->reviewerName) && str_contains(Str::lower($draftText), Str::lower((string) $input->reviewerName))) {
            return 'openai_rating_only_used_reviewer_name';
        }

        return null;
    }

    private function ratingOnlyReplyInventsDetails(string $draftText, ReviewReplyGenerationInput $input): bool
    {
        if (preg_match('/\b(?:experience|visit(?:ed)?|cocktails?|drinks?|satisfied|satisfaction)\b/i', $draftText) === 1) {
            return true;
        }

        foreach (['service', 'food', 'wait time', 'atmosphere', 'parking', 'price'] as $term) {
            if ($this->containsTerm($draftText, $term) && ! collect($input->reviewAspects)->contains(
                fn (array $aspect): bool => $this->containsTerm((string) $aspect['label'], $term)
                    || $this->containsTerm($term, (string) $aspect['label']),
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true when a rating-only reply has usable safe aspects (Food/Service/Atmosphere)
     * but the reply text ignores them entirely.
     */
    private function ratingOnlyReplyIgnoresSafeAspects(string $draftText, ReviewReplyGenerationInput $input): bool
    {
        $safeLabels = ['Food', 'Service', 'Atmosphere'];
        $aspectLabels = array_column($input->reviewAspects, 'label');
        $availableSafe = array_intersect($safeLabels, $aspectLabels);

        if ($availableSafe === []) {
            return false;
        }

        $usedLabels = $this->reviewAspectLabelsUsed($draftText, $input->reviewAspects);
        $usedSafe = array_intersect($safeLabels, $usedLabels);

        return $usedSafe === [];
    }

    /**
     * Detects when a reply repeats a full name from the review text that is not the reviewer.
     */
    private function replyRepeatsThirdPartyName(string $draftText, ReviewReplyGenerationInput $input): bool
    {
        $reviewText = $input->textUsedForReply ?: $input->reviewText;

        if (blank($reviewText)) {
            return false;
        }

        // Extract potential full names from review text (two capitalized words in sequence)
        $names = [];
        if (preg_match_all('/\b([A-Z][a-zà-ü]+)\s+([A-Z][a-zà-ü]+)\b/u', (string) $reviewText, $matches) === false) {
            return false;
        }

        $knownNonPersonNames = [
            // Menu items / dish names
            'lemon pepper wings', 'lemon pepper', 'crispy cauliflower', 'cauliflower bites',
            'skyline meatballs', 'grilled ribeye', 'strawberry cheesecake',
            'buffalo wings', 'chicken wings', 'garlic bread', 'onion rings',
            'french fries', 'sweet potato', 'mac cheese', 'mac and cheese',
            'fish chips', 'fish and chips', 'chocolate cake', 'ice cream',
            'mashed potatoes', 'green beans', 'caesar salad', 'garden salad',
            'tomato soup', 'chicken soup', 'clam chowder',
            // Generic venue / location terms
            'new york', 'los angeles', 'san francisco', 'las vegas',
            'palo alto', 'santa monica', 'beverly hills',
            'happy hour', 'live music', 'rooftop bar', 'wine bar',
            'outdoor seating', 'private room', 'main street',
            // Common review phrases that aren\'t people
            'great service', 'amazing food', 'good time', 'nice place',
            'would recommend', 'highly recommend', 'definitely recommend',
            'will definitely', 'will be', 'will come', 'come back',
            'looking forward', 'next time', 'first time', 'second time',
            'every time', 'long time', 'short wait', 'long wait',
            'minutes wait', 'hour wait',
        ];

        foreach ($matches[0] as $i => $fullName) {
            $firstName = $matches[1][$i] ?? '';
            if (in_array(mb_strtolower($firstName), ['the', 'this', 'that', 'with', 'from', 'and', 'for', 'our', 'your', 'their', 'some', 'many', 'each', 'every', 'other', 'such', 'what', 'when', 'where', 'which'], true)) {
                continue;
            }
            $lowerFullName = mb_strtolower($fullName);
            $isKnownNonPerson = false;
            foreach ($knownNonPersonNames as $nonPerson) {
                if (str_contains($lowerFullName, $nonPerson) || str_contains($nonPerson, $lowerFullName)) {
                    $isKnownNonPerson = true;
                    break;
                }
            }
            if ($isKnownNonPerson) {
                continue;
            }
            $names[] = $fullName;
        }

        $names = array_unique($names);

        if ($names === []) {
            return false;
        }

        // Filter out business/location names and reviewer name
        $businessName = $input->businessName ?? '';
        $locationName = $input->locationName ?? '';
        $reviewerName = $input->reviewerName ?? '';
        $filteredNames = array_filter($names, function (string $name) use ($businessName, $locationName, $reviewerName): bool {
            $lower = mb_strtolower($name);

            return $lower !== mb_strtolower($businessName)
                && $lower !== mb_strtolower($locationName)
                && $lower !== mb_strtolower($reviewerName);
        });

        if ($filteredNames === []) {
            return false;
        }

        $lowerReply = mb_strtolower($draftText);

        foreach ($filteredNames as $name) {
            if (str_contains($lowerReply, mb_strtolower($name))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true when a rating-only safety failure is retryable with a correction prompt.
     */
    private function replyHasThirdPartyPerspectiveMismatch(string $draftText, ReviewReplyGenerationInput $input): bool
    {
        $reviewText = $input->textUsedForReply ?: $input->reviewText;

        if (blank($reviewText)) {
            return false;
        }

        $lowerDraft = mb_strtolower($draftText);
        $reviewerName = mb_strtolower(trim((string) $input->reviewerName));

        // Extract potential full names from review (two capitalized words)
        $names = [];
        if (preg_match_all('/\b([A-Z][a-z\x{00C0}-\x{024F}]+)\s+([A-Z][a-z\x{00C0}-\x{024F}]+)\b/u', (string) $reviewText, $matches) !== false && $matches !== []) {
            $stopWords = ['the', 'this', 'that', 'with', 'from', 'and', 'for', 'our', 'your', 'their', 'some', 'many', 'each', 'every', 'other', 'such', 'what', 'when', 'where', 'which', 'imagine', 'picture'];
            foreach ($matches[0] as $j => $fullName) {
                $firstName = $matches[1][$j] ?? '';
                if (in_array(mb_strtolower($firstName), $stopWords, true)) {
                    continue;
                }
                $names[] = mb_strtolower($fullName);
            }
        }

        if ($names === []) {
            return false;
        }

        // Check if any third-party name is in the review but NOT the reviewer
        $thirdPartyNames = array_filter(array_unique($names), function (string $name) use ($reviewerName): bool {
            return $name !== $reviewerName;
        });

        if ($thirdPartyNames === []) {
            return false;
        }

        // Check if the reply uses first-party possessive language for third-party incidents
        $firstPartyPossessives = ['your anniversary', 'your wife', 'your husband', 'your celebration', 'your special evening', 'your special day', 'your big day', 'your event', 'your birthday', 'your party'];

        foreach ($firstPartyPossessives as $phrase) {
            if (str_contains($lowerDraft, $phrase)) {
                // Check if there is a third-party name in the review
                return true;
            }
        }

        return false;
    }

    private function isRatingOnlyRetryableSafetyFailure(string $failureReason): bool
    {
        return in_array($failureReason, [
            'openai_rating_only_invented_details',
            'openai_rating_only_used_reviewer_name',
            'openai_rating_only_ignored_safe_aspects',
            'openai_empty_response',
            'openai_repeats_third_party_name',
            'openai_third_party_perspective_mismatch',
        ], true);
    }

    /**
     * Builds a strict correction instruction for rating-only reviews whose first AI output was rejected.
     */
    private function ratingOnlySafetyCorrectionInstruction(ReviewReplyGenerationInput $input): string
    {
        $language = $input->language ?? 'en';
        $languageName = match ($language) {
            'ro' => 'Romanian',
            'en' => 'English',
            'es' => 'Spanish',
            'fr' => 'French',
            'de' => 'German',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            default => 'the review language',
        };

        $aspectHint = '';
        $safeLabels = ['Food', 'Service', 'Atmosphere'];
        $availableSafe = array_intersect($safeLabels, array_column($input->reviewAspects, 'label'));
        if ($availableSafe !== []) {
            $labelNames = match ($language) {
                'ro' => 'mu00e2ncarea, servirea u0219i atmosfera',
                'es' => 'la comida, el servicio y el ambiente',
                'fr' => 'la nourriture, le service et lu2019ambiance',
                'de' => 'das Essen, den Service und die Atmosphu00e4re',
                'it' => 'il cibo, il servizio e lu2019atmosfera',
                'pt' => 'a comida, o serviu00e7o e o ambiente',
                default => 'the food, service, and atmosphere',
            };
            $labelList = implode(', ', array_map('ucfirst', array_map('strtolower', array_values($availableSafe))));
            $aspectHint = " The review includes safe aspect labels: {$labelList}. Naturally mention {$labelNames}. ";
        }

        return "Rewrite this rating-only reply in {$languageName}.{$aspectHint}Rules: "
            .'Do not mention visit, dinner, lunch, staff, experience, return, '
            .'satisfaction, cocktails, drinks, wait time, parking, or any detail that is not explicitly '
            .'present in the safe review aspect data. If safe aspect labels (Food, Service, Atmosphere) are present, '
            .'mention them naturally and concisely u2014 do not ignore them. If no review text and no usable aspects, '
            .'only thank them for the rating. Keep it short and natural. Vary wording using recent reply history. '
            .'Same default language as location/business. Do not use the reviewer name. Output only the reply text.';
    }

    /**
     * @return array<string, bool>
     */
    private function emptyLanguageQualityFlags(): array
    {
        return [
            'language_quality_obvious_broken_grammar' => false,
            'language_quality_mixed_language' => false,
            'language_quality_corrupted_diacritics' => false,
            'language_quality_placeholder' => false,
            'language_quality_forbidden_phrase' => false,
            'romanian_missing_auxiliary' => false,
            'romanian_broken_ne_hyphen' => false,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function languageQualityFlags(string $draftText, ReviewReplyGenerationInput $input): array
    {
        $expectedLanguage = $this->reviewReplyLanguageResolver->normalizeLocale($input->language ?? $input->originalLanguage);
        $knownBadPatterns = $expectedLanguage === null ? [] : ($this->knownBadLanguagePatterns[$expectedLanguage] ?? []);
        $knownBadMatches = collect($knownBadPatterns)->contains(
            fn (string $pattern): bool => preg_match($pattern, $draftText) === 1,
        );
        $romanianMissingAuxiliary = $expectedLanguage === 'ro'
            && preg_match('/\bcă\s+(?:avut|plecat|întâlnit|intalnit|remarcat|găsit|gasit|semnalat|observat|apreciat|evaluat|menționat|mentionat)\b/ui', $draftText) === 1;
        $romanianBrokenNeHyphen = $expectedLanguage === 'ro'
            && preg_match('/\bne-\s*(?:semnalat|evaluat|acordat|vizitat|apreciat)\b/ui', $draftText) === 1;
        $englishFallbackInNonEnglishReply = $expectedLanguage !== null
            && $expectedLanguage !== 'en'
            && preg_match('/\b(?:thank you for (?:your|the) (?:review|feedback)|thanks for (?:your|the) (?:review|feedback)|we are (?:glad|sorry))\b/i', $draftText) === 1;

        return [
            'language_quality_obvious_broken_grammar' => $knownBadMatches,
            'language_quality_mixed_language' => $englishFallbackInNonEnglishReply || $this->hasLanguageMismatch($draftText, $input),
            'language_quality_corrupted_diacritics' => preg_match('/\b(?i:Ber\s+ria|Ia\s+i|Mul\s+umim)\b|�|Ã.|Â./u', $draftText) === 1
                || $this->hasDiacriticsPreservationIssue($draftText, $input->preserveTerms),
            'language_quality_placeholder' => preg_match('/\[[^]]*(?:business|contact)[^]]*]|\{+\s*(?:business_name|contact)\s*}+|\bTODO\b/ui', $draftText) === 1,
            'language_quality_forbidden_phrase' => collect($input->forbiddenPhrases)->contains(
                fn (string $phrase): bool => $phrase !== '' && str_contains(Str::lower($draftText), Str::lower($phrase)),
            ),
            'romanian_missing_auxiliary' => $romanianMissingAuxiliary,
            'romanian_broken_ne_hyphen' => $romanianBrokenNeHyphen,
        ];
    }

    private function languageQualityCorrectionInstruction(ReviewReplyGenerationInput $input, string $draftText): string
    {
        $locale = $this->reviewReplyLanguageResolver->normalizeLocale($input->language ?? $input->originalLanguage);
        $language = match ($locale) {
            'ro' => 'Romanian',
            'en' => 'English',
            'es' => 'Spanish',
            'fr' => 'French',
            'de' => 'German',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'nl' => 'Dutch',
            'pl' => 'Polish',
            'tr' => 'Turkish',
            'el' => 'Greek',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'zh' => 'Chinese',
            'ar' => 'Arabic',
            default => 'the review language',
        };

        $reviewLanguageHint = '';
        if ($input->textUsedForReply !== '' && $input->textUsedForReply !== null) {
            $reviewPreview = Str::limit(Str::squish($input->textUsedForReply), 80, '');
            $reviewLanguageHint = " The original review was written in {$language}: \"{$reviewPreview}\"";
        }

        return "Rewrite the reply in {$language}.{$reviewLanguageHint} Do not reply in a different language. Keep the same meaning. Do not add new details. Output only the reply text.";
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveGenerator(array $options, AiReplyResolvedSettings $aiReplySettings, ?string $preflightFailureReason): ReviewReplyGeneratorInterface
    {
        if ($preflightFailureReason !== null) {
            return $this->reviewReplyGeneratorResolver->fallback();
        }

        return $this->reviewReplyGeneratorResolver->resolve(
            providerOverride: 'openai',
            forceAi: true,
            forceRuleBased: false,
            modelOverride: $aiReplySettings->model,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function aiPreflightFailureReason(ReviewReplyGenerationInput $input, AiReplyResolvedSettings $aiReplySettings, array $options): ?string
    {
        if ((bool) ($options['no_ai'] ?? false)) {
            return 'provider_disabled_by_option';
        }

        if (! $input->isRatingOnly) {
            if (! $aiReplySettings->globalEnabled) {
                return 'provider_disabled';
            }

            $explicitAi = ($options['provider'] ?? null) === 'openai' || (bool) ($options['ai'] ?? false);

            if (! $aiReplySettings->enabled && ! $explicitAi) {
                return 'provider_disabled';
            }
        }

        if (! filled($aiReplySettings->model)) {
            return 'missing_model';
        }

        if (! $this->reviewReplyGeneratorResolver->openAiConfigured($aiReplySettings->model)) {
            return 'openai_not_configured';
        }

        return null;
    }

    private function generationInput(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, string $strategy, bool $requiresApproval, AiReplyResolvedSettings $aiReplySettings): ReviewReplyGenerationInput
    {
        $review->loadMissing(['location', 'tenant']);
        $languageResolution = $this->reviewReplyLanguageResolver->resolve($review, $analysisResult);
        $review->forceFill([
            'reply_language' => $languageResolution->replyLanguage,
            'reply_language_source' => $languageResolution->replyLanguageSource,
            'language_metadata_conflict' => $languageResolution->languageMetadataConflict,
        ])->saveQuietly();
        $escalationReason = $this->escalationReason($languageResolution->textUsedForReply, $analysisResult);
        $businessType = IndustryOnboardingSetting::query()
            ->where('tenant_id', $review->tenant_id)
            ->value('industry');
        $seoContext = $review->location === null
            ? [
                'business_name' => null,
                'city' => null,
                'state' => null,
                'country' => null,
                'business_categories' => [],
                'grounded_review_terms' => [],
                'safe_business_terms' => [],
                'seo_terms' => [],
            ]
            : $this->reviewReplySeoContextService->contextFor($review->location, $analysisResult, $review);
        $reviewAspects = $this->reviewAspectExtractor->extract($review);
        $detailSupport = $this->supportedReplyDetails($review, $analysisResult, $languageResolution->textUsedForReply, $reviewAspects);
        $hasWrittenReview = $this->hasWrittenReview($review, $languageResolution->textUsedForReply);
        $filteredTopics = $this->filterGroundedReplyTerms($analysisResult?->topics ?? [], $detailSupport['grounding_text'], $detailSupport['highlight_text']);
        $filteredComplaintCategories = $this->filterGroundedReplyTerms($analysisResult?->complaint_categories ?? [], $detailSupport['grounding_text'], $detailSupport['highlight_text']);
        $filteredPraiseCategories = $this->filterGroundedReplyTerms($analysisResult?->praise_categories ?? [], $detailSupport['grounding_text'], $detailSupport['highlight_text']);
        $reviewMode = $this->reviewMode($review, $analysisResult, $hasWrittenReview, $detailSupport['positive'], $detailSupport['negative']);
        $preserveTerms = $this->preserveTerms($review, $seoContext);
        $trustedReviewHighlights = $this->trustedReviewHighlights($analysisResult?->review_highlights ?? [], $detailSupport['grounding_text'], $detailSupport['highlight_text']);
        $contextAnalysis = $this->reviewReplyContextAnalyzer->analyze($review, $analysisResult, $seoContext, $detailSupport);
        $forbiddenPhrases = $this->safeStringList(array_merge(
            $brandVoice?->forbidden_phrases ?? [],
            $aiReplySettings->forbiddenPhrases,
        ));
        $approvedPhrases = $this->safeStringList(array_merge(
            $brandVoice?->approved_phrases ?? [],
            $aiReplySettings->approvedPhrases,
        ));
        $language = $languageResolution->replyLanguage;

        $reviewUnderstanding = $this->reviewUnderstanding($review, $analysisResult, $detailSupport, $contextAnalysis, $language, $reviewMode);

        return new ReviewReplyGenerationInput(
            tenantId: (int) $review->tenant_id,
            locationId: (int) $review->location_id,
            reviewId: (int) $review->id,
            locationName: $this->safeText($review->location?->name),
            rating: $review->rating === null ? null : (int) $review->rating,
            reviewText: $this->safeText($review->review_text),
            originalReviewText: $this->safeText($review->original_review_text),
            originalLanguage: $this->safeText($review->original_language),
            sentiment: $this->safeText($analysisResult?->sentiment ?? $review->sentiment),
            riskLevel: $this->safeText($analysisResult?->risk_level),
            riskScore: $analysisResult?->risk_score === null ? null : (int) $analysisResult->risk_score,
            businessName: $seoContext['business_name'],
            city: $seoContext['city'],
            state: $seoContext['state'],
            country: $seoContext['country'],
            businessCategories: array_values(array_filter([
                $this->safeText($businessType),
                ...$seoContext['business_categories'],
            ])),
            groundedReviewTerms: $seoContext['grounded_review_terms'],
            safeBusinessTerms: $seoContext['safe_business_terms'],
            seoTerms: $seoContext['seo_terms'],
            supportedDetails: $detailSupport['all'],
            supportedPositiveDetails: $detailSupport['positive'],
            supportedNegativeDetails: $detailSupport['negative'],
            preserveTerms: $this->uniqueReplyTerms(array_values(array_filter([
                ...$preserveTerms,
                $this->safeText($review->reviewer_name),
            ]))),
            reviewAspects: $reviewAspects,
            replyNeeded: (bool) ($analysisResult?->reply_needed ?? true),
            topics: $filteredTopics,
            complaintCategories: $filteredComplaintCategories,
            praiseCategories: $filteredPraiseCategories,
            reviewHighlights: $trustedReviewHighlights,
            reviewTextHighlights: $this->extractReviewTextHighlights($languageResolution->textUsedForReply, $reviewAspects),
            hasOwnerAnswer: $this->reviewHasOwnerAnswer($review),
            recommendedAction: $this->safeText($analysisResult?->recommended_action),
            brandVoiceTone: $this->safeText($brandVoice?->tone),
            brandVoiceStyle: $this->safeText($brandVoice?->summary()),
            settingTone: $this->safeText($aiReplySettings->tone),
            forbiddenPhrases: $forbiddenPhrases,
            approvedPhrases: $approvedPhrases,
            reviewAnalysis: $this->safeArray(array_merge($contextAnalysis['review_analysis'], [
                'review_understanding' => $reviewUnderstanding,
            ])),
            trustedContext: $this->safeArray($contextAnalysis['trusted_context']),
            localKeywordPlan: $this->safeArray($contextAnalysis['local_keyword_plan']),
            styleHints: $this->safeArray(array_merge(
                $this->manualReplyStyleHints($review, $language),
                ['recent_suggested_replies' => $this->recentSuggestedRepliesForAntiRepetition($review)],
            )),
            complianceNotes: $this->safeText($brandVoice?->compliance_notes),
            defaultApologyStyle: $this->safeText($brandVoice?->default_apology_style),
            aiReplyModel: $this->safeText($aiReplySettings->model),
            aiPromptVersion: $this->safeText($aiReplySettings->promptVersion),
            aiReasoningEffort: $this->safeText($aiReplySettings->reasoningEffort),
            aiMaxOutputTokens: $aiReplySettings->maxOutputTokens,
            seoMode: $aiReplySettings->seoMode,
            language: $language,
            hasWrittenReview: $hasWrittenReview,
            reviewMode: $reviewMode,
            requiresApproval: $requiresApproval,
            replyStrategy: $strategy,
            reviewerName: $this->safeText($review->reviewer_name),
            textUsedForReply: $this->safeText($languageResolution->textUsedForReply) ?? '',
            replyLanguageSource: $languageResolution->replyLanguageSource,
            languageMetadataConflict: $languageResolution->languageMetadataConflict,
            providerOriginalLanguageWithoutOriginalText: $languageResolution->providerOriginalLanguageWithoutOriginalText,
            isRatingOnly: $languageResolution->isRatingOnly,
            businessPrimaryLanguage: $languageResolution->isRatingOnly ? $languageResolution->replyLanguage : null,
            publicContactMethod: $aiReplySettings->offlineResolutionEnabled ? $aiReplySettings->replyContactEmail : null,
            requiresHumanEscalation: $escalationReason !== null,
            escalationReason: $escalationReason,
            recentReplyHistory: $this->recentReplyHistory($review),
        );
    }

    private function escalationReason(string $reviewText, ?ReviewAnalysisResult $analysisResult): ?string
    {
        $text = Str::lower($reviewText);
        $categories = [
            'fraud_or_deception' => '/\b(fraud|scam|bait[ -]and[ -]switch|intentional(?:ly)? deceiv|înșelătorie|fraude?|estafa|truffa)\b/ui',
            'discrimination_or_harassment' => '/\b(discriminat|harass|hate incident|rasis|racis|sexism|hărțuire|acoso)\b/ui',
            'injury_or_safety' => '/\b(injur(?:y|ed)|safety hazard|food poisoning|foodborne|hospital|rănit|accident|intoxica|avvelenamento)\b/ui',
            'theft_or_criminal_conduct' => '/\b(theft|stole|stolen|assault|criminal conduct|furt|furat|agresiune|robo)\b/ui',
            'legal_or_regulatory' => '/\b(lawyer|legal action|lawsuit|regulator|regulatory complaint|avocat|proces|autoritatea|abogado|denuncia)\b/ui',
            'serious_staff_misconduct' => '/\b(serious staff misconduct|employee misconduct|sexual misconduct|staff threatened|amenințat)\b/ui',
            'severe_service_failure' => '/\b(reservation (?:was )?(?:cancelled|canceled|lost)|event (?:was )?ruined|left stranded)\b/ui',
        ];

        foreach ($categories as $category => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $category;
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function recentReplyHistory(Review $review): array
    {
        $suggested = ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->where('review_id', '!=', $review->id)
            ->latest('id')
            ->limit(8)
            ->pluck('draft_text');
        $ownerReplies = Review::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->whereKeyNot($review->id)
            ->latest('id')
            ->limit(8)
            ->get(['owner_answer', 'owner_reply_text'])
            ->map(fn (Review $recentReview): ?string => $recentReview->owner_answer ?: $recentReview->owner_reply_text);

        return $suggested->concat($ownerReplies)
            ->filter(fn (?string $reply): bool => filled($reply))
            ->map(fn (string $reply): string => Str::limit(Str::squish($reply), 180, ''))
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }

    private function sanitize(string $draft, ?BrandVoiceSetting $brandVoice, ?AiReplyResolvedSettings $aiReplySettings = null): string
    {
        $draft = preg_replace('/https?:\/\/\S+/i', '', $draft) ?? $draft;
        $draft = preg_replace('/\b(?:as an?\s+)?AI\b/i', '', $draft) ?? $draft;
        $draft = preg_replace('/\b(?:risk score|internal risk|internal analysis|provider raw payload)\b[^.]*\.?/i', '', $draft) ?? $draft;
        $draft = preg_replace('/\s+/', ' ', $draft) ?? $draft;

        return trim($draft);
    }

    /**
     * @param  array{all: array<int, string>, positive: array<int, string>, negative: array<int, string>, grounding_text: string, highlight_text: string}  $detailSupport
     * @param  array{review_analysis: array<string, mixed>, trusted_context: array<string, mixed>, local_keyword_plan: array<string, mixed>}  $contextAnalysis
     * @return array<string, mixed>
     */
    private function reviewUnderstanding(Review $review, ?ReviewAnalysisResult $analysisResult, array $detailSupport, array $contextAnalysis, ?string $language, string $reviewMode): array
    {
        $reviewText = trim((string) ($review->review_text ?: $review->original_review_text ?: ''));
        $rating = (int) ($review->rating ?? 0);
        $ratingSentiment = match (true) {
            ! $this->hasWrittenReview($review) => 'rating_only',
            $reviewMode === 'mixed_written' => 'mixed',
            ($analysisResult?->sentiment ?? $review->sentiment) === 'negative' || $rating <= 2 => 'negative',
            ($analysisResult?->sentiment ?? $review->sentiment) === 'neutral' || $rating === 3 => 'neutral',
            default => 'positive',
        };

        return [
            'review_language' => $language,
            'rating_sentiment' => $ratingSentiment,
            'exact_highlights' => $this->reviewGroundedPhrases($reviewText, $detailSupport['positive'], positive: true),
            'explicit_complaints' => $this->reviewGroundedPhrases($reviewText, $detailSupport['negative'], positive: false),
            'staff_names' => array_values((array) data_get($contextAnalysis, 'review_analysis.named_staff_or_people', [])),
            'customer_name' => $this->safeText($review->reviewer_name),
            'should_invite_offline_followup' => in_array($ratingSentiment, ['negative', 'mixed'], true) && $rating <= 2,
            'safety_notes' => [],
        ];
    }

    /**
     * @param  array<int, string>  $groundedTerms
     * @return array<int, string>
     */
    private function reviewGroundedPhrases(string $reviewText, array $groundedTerms, bool $positive): array
    {
        $phrases = [];

        foreach ($groundedTerms as $term) {
            if (filled($term)) {
                $phrases[] = $term;
            }
        }

        foreach ($this->reviewClauses($reviewText) as $clause) {
            $lower = mb_strtolower($clause);
            $matchesSentiment = $positive
                ? preg_match('/\b(great|excellent|perfect|stunning|vibrant|relaxed|creative|strong|comfortable|impeccable|decent|nice|bun[aă]|foarte bun[aă]|minunat[aă])\b/u', $lower) === 1
                : preg_match('/\b(waited|wait|inattentive|false advertising|confusion|frustration|sucks|not|bad|slow|over an hour|scump|rău|dezamăgit)\b/u', $lower) === 1;

            if ($matchesSentiment) {
                $phrases[] = $clause;
            }
        }

        return array_values(array_unique(array_slice(array_filter(array_map(
            fn (string $phrase): ?string => $this->cleanReviewPhrase($phrase),
            $phrases,
        )), 0, 5)));
    }

    /**
     * @return array<int, string>
     */
    private function reviewClauses(string $reviewText): array
    {
        if (trim($reviewText) === '') {
            return [];
        }

        $parts = preg_split('/[.!?;,\n]+/u', $reviewText) ?: [];

        return array_values(array_filter(array_map(
            fn (string $part): string => trim($part),
            $parts,
        ), fn (string $part): bool => $part !== '' && mb_strlen($part) <= 90));
    }

    private function cleanReviewPhrase(string $phrase): ?string
    {
        $phrase = str($phrase)
            ->replaceMatches('/https?:\/\/\S+/i', '')
            ->replaceMatches('/[^\p{L}\p{N}& .,\'’\/-]/u', ' ')
            ->squish()
            ->toString();

        return filled($phrase) ? Str::limit($phrase, 90, '') : null;
    }

    /**
     * @return array{result: ReviewReplyGenerationResult, draft_text: string, grounding_diagnostics: array{unsupported_terms: array<int, string>, seo_terms_used: array<int, string>, soft_unsupported_terms: array<int, string>, grounding_warnings: array<int, string>}, quality_evaluation: ReviewReplyQualityEvaluation, input: ReviewReplyGenerationInput}
     */
    private function providerDraftAttempt(ReviewReplyGeneratorInterface $provider, ReviewReplyGenerationInput $input, Review $review, ?BrandVoiceSetting $brandVoice, ?AiReplyResolvedSettings $aiReplySettings): array
    {
        $result = $provider->generate($input);
        $draftText = $this->sanitize($result->draftText, $brandVoice, $aiReplySettings);
        $groundingDiagnostics = $result->provider === 'openai_v2'
            ? $this->groundingDiagnostics($draftText, $input)
            : $this->emptyGroundingDiagnostics();
        $qualityEvaluation = $this->qualityEvaluation($draftText, $review, $input, $groundingDiagnostics);

        return [
            'result' => $result,
            'draft_text' => $draftText,
            'grounding_diagnostics' => $groundingDiagnostics,
            'quality_evaluation' => $qualityEvaluation,
            'input' => $input,
        ];
    }

    private function shouldRetryQualityRewrite(ReviewReplyGenerationResult $result, ReviewReplyQualityEvaluation $qualityEvaluation): bool
    {
        return $result->provider === 'openai_v2'
            && ! $qualityEvaluation->passed
            && filled($qualityEvaluation->rewriteInstruction);
    }

    /**
     * @return array<int, string>
     */
    private function blockedPhrases(?BrandVoiceSetting $brandVoice, ?AiReplyResolvedSettings $aiReplySettings = null): array
    {
        return array_values(array_filter(array_unique(array_merge(
            $this->blockedPhrases,
            $brandVoice?->forbidden_phrases ?? [],
            $aiReplySettings?->forbiddenPhrases ?? [],
        ))));
    }

    private function safeText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace('/https?:\/\/\S+/i', '[redacted-url]', $value) ?? $value;
        $value = preg_replace('/\b(authorization|api[_-]?key|access[_-]?token|refresh[_-]?token|token|cookie|session[_-]?id|csrf[_-]?token|password)\s*[:=]\s*\S+/i', '$1=[redacted]', $value) ?? $value;
        $value = preg_replace('/([?&](?:token|access_token|refresh_token|api_key|session|session_id|csrf|csrf_token)=)[^&\s]+/i', '$1[redacted]', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim(Str::limit($value, 1200, ''));
    }

    private function hasWrittenReview(Review $review, ?string $textUsedForReply = null): bool
    {
        $text = trim((string) ($textUsedForReply ?? $this->reviewReplyLanguageResolver->resolve($review)->textUsedForReply));

        if ($text === '') {
            return false;
        }

        return preg_match('/\p{L}|\p{N}/u', $text) === 1;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function safeStringList(array $values): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $value): ?string => $this->safeText((string) $value),
            $values,
        )));
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<int|string, mixed>
     */
    private function safeArray(array $values): array
    {
        $safe = [];

        foreach ($values as $key => $value) {
            $normalizedKey = str((string) $key)->lower()->toString();

            if (in_array($normalizedKey, [
                'authorization',
                'auth',
                'api_key',
                'access_token',
                'refresh_token',
                'cookie',
                'cookies',
                'session',
                'session_id',
                'csrf',
                'csrf_token',
                'token',
                'password',
                'credentials',
                'profile_url',
                'profile_image_url',
                'reviewer_profile_url',
                'reviewer_profile_image_url',
                'image_url',
                'image_urls',
                'images',
                'url',
                'urls',
                'xpath',
                'raw_payload',
                'payload_json',
                'provider_raw_payloads',
            ], true)) {
                continue;
            }

            if (is_array($value)) {
                $safe[$key] = $this->safeArray($value);

                continue;
            }

            $safe[$key] = is_string($value) ? $this->safeText($value) : $value;
        }

        return $safe;
    }

    /**
     * @param  array<int|string, mixed>  $highlights
     * @return array<int, array<string, string>>
     */
    private function trustedReviewHighlights(array $highlights, string $groundingText, string $highlightText): array
    {
        $trustedHighlights = [];

        foreach ($highlights as $highlight) {
            if (! is_array($highlight)) {
                continue;
            }

            $trustedHighlight = [];

            foreach (['feature', 'topic', 'category'] as $key) {
                $cleaned = $this->cleanReplyDetailTerm(isset($highlight[$key]) ? (string) $highlight[$key] : null);

                if ($cleaned === null || ! $this->replyTermIsGrounded($cleaned, $groundingText, $highlightText)) {
                    continue;
                }

                $trustedHighlight[$key] = $cleaned;
            }

            if ($trustedHighlight === []) {
                continue;
            }

            if (isset($highlight['assessment']) && filled((string) $highlight['assessment'])) {
                $trustedHighlight['assessment'] = Str::lower((string) $highlight['assessment']);
            }

            $trustedHighlights[] = $trustedHighlight;
        }

        return $trustedHighlights;
    }

    /**
     * @return array{failure_reason: ?string, openai_status: ?int, openai_error_code: ?string, openai_error_type: ?string, openai_safe_message: ?string, openai_response_shape: ?array<string, mixed>, openai_retry_after: ?string, openai_retryable: bool, openai_message_classification: ?string, openai_attempts: int, unsupported_terms: array<int, string>}
     */
    private function safeFailureDiagnostics(?Throwable $exception): array
    {
        if ($exception === null) {
            return [
                'failure_reason' => null,
                'openai_status' => null,
                'openai_error_code' => null,
                'openai_error_type' => null,
                'openai_safe_message' => null,
                'openai_response_shape' => null,
                'openai_retry_after' => null,
                'openai_retryable' => false,
                'openai_message_classification' => null,
                'openai_attempts' => 0,
                'unsupported_terms' => [],
                'provider_exception_class' => null,
                'provider_exception_message' => null,
                'provider_exception_stage' => null,
            ];
        }

        if ($exception instanceof OpenAiReviewReplyGenerationException) {
            return [
                'failure_reason' => $exception->fallbackReason,
                'openai_status' => $exception->status,
                'openai_error_code' => $exception->errorCode,
                'openai_error_type' => $exception->errorType,
                'openai_safe_message' => $exception->safeMessage,
                'openai_response_shape' => $exception->responseShape,
                'openai_retry_after' => $exception->retryAfter,
                'openai_retryable' => $exception->retryable,
                'openai_message_classification' => $exception->messageClassification,
                'openai_attempts' => $exception->attempts,
                'unsupported_terms' => $exception->unsupportedTerms,
                'provider_exception_class' => get_class($exception),
                'provider_exception_message' => $this->safeText($exception->getMessage()),
                'provider_exception_stage' => 'preflight_or_safety',
            ];
        }

        return [
            'failure_reason' => match (true) {
                $exception instanceof ConnectionException => 'openai_network_error',
                $exception instanceof RequestException => 'openai_unknown_error',
                default => 'openai_unknown_error',
            },
            'openai_status' => null,
            'openai_error_code' => null,
            'openai_error_type' => null,
            'openai_safe_message' => $this->safeText($exception->getMessage()),
            'openai_response_shape' => null,
            'openai_retry_after' => null,
            'openai_retryable' => false,
            'openai_message_classification' => null,
            'openai_attempts' => 1,
            'unsupported_terms' => [],
            'provider_exception_class' => get_class($exception),
            'provider_exception_message' => $this->safeText($exception->getMessage()),
            'provider_exception_stage' => 'catch_generic',
        ];
    }

    private function aiDraftShouldFallback(string $draftText, ReviewReplyGenerationInput $input): bool
    {
        $lower = str($draftText)->lower()->toString();
        $allowedContext = $this->allowedGroundingContext($input);

        foreach ([
            'provider_raw_payload',
            'provider raw payload',
            'profile_url',
            'profile_image_url',
            'risk score',
            'as an ai',
            'api key',
            'authorization header',
            'csrf',
            'cookie',
            'session token',
            'internal seo',
            'internal risk',
            'award-winning',
            'award winning',
            'best in town',
            'guaranteed',
            'we guarantee',
            'legal advice',
            'medical advice',
            'liable',
            'liability',
        ] as $blockedPattern) {
            if (str_contains($lower, $blockedPattern)) {
                return true;
            }
        }

        foreach (['refund', 'refunds', 'compensation', 'discount', 'discounts', 'coupon', 'offer', 'offers', 'event', 'events', 'certified', 'certification'] as $highImpactTerm) {
            if ($this->containsTerm($draftText, $highImpactTerm) && ! $this->termIsAllowedByContext($highImpactTerm, $allowedContext)) {
                return true;
            }
        }

        if (preg_match('/https?:\/\/\S+/i', $draftText) === 1) {
            return true;
        }

        if (preg_match('/\b(fuck|shit|bitch|asshole|slur)\b/i', $draftText) === 1) {
            return true;
        }

        foreach ($input->seoTerms as $term) {
            if (! filled($term)) {
                continue;
            }

            if (substr_count($lower, str($term)->lower()->toString()) > 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{unsupported_terms: array<int, string>, seo_terms_used: array<int, string>, soft_unsupported_terms: array<int, string>, grounding_warnings: array<int, string>}
     */
    private function groundingDiagnostics(string $draftText, ReviewReplyGenerationInput $input): array
    {
        $unsupportedTerms = [];
        $softUnsupportedTerms = [];
        $allowedContext = $this->allowedGroundingContext($input);
        $activeCategoryTerms = $this->activeCategoryTerms($input);

        foreach ($this->allCategoryMappedTerms() as $term) {
            if (! $this->containsTerm($draftText, $term)) {
                continue;
            }

            if ($this->termIsAllowedByContext($term, $allowedContext)) {
                continue;
            }

            if (isset($activeCategoryTerms[$this->termKey($term)])) {
                $softUnsupportedTerms[] = $term;

                continue;
            }

            $unsupportedTerms[] = $term;
        }

        $seoTermsUsed = array_values(array_filter(
            $input->seoTerms,
            fn (string $term): bool => filled($term) && $this->containsTerm($draftText, $term),
        ));
        $softUnsupportedTerms = array_values(array_unique($softUnsupportedTerms));

        return [
            'unsupported_terms' => array_values(array_unique($unsupportedTerms)),
            'seo_terms_used' => array_values(array_unique($seoTermsUsed)),
            'soft_unsupported_terms' => $softUnsupportedTerms,
            'grounding_warnings' => array_map(
                fn (string $term): string => 'category_compatible_unmentioned_term:'.$term,
                $softUnsupportedTerms,
            ),
        ];
    }

    /**
     * @return array{unsupported_terms: array<int, string>, seo_terms_used: array<int, string>, soft_unsupported_terms: array<int, string>, grounding_warnings: array<int, string>}
     */
    private function emptyGroundingDiagnostics(): array
    {
        return [
            'unsupported_terms' => [],
            'seo_terms_used' => [],
            'soft_unsupported_terms' => [],
            'grounding_warnings' => [],
        ];
    }

    /**
     * @return array{normalized_text: string, words: array<string, bool>, stems: array<string, bool>}
     */
    private function allowedGroundingContext(ReviewReplyGenerationInput $input): array
    {
        $values = array_merge([
            $input->textUsedForReply,
            $input->businessName,
            $input->locationName,
            $input->city,
            $input->state,
            $input->country,
        ], $this->genericAllowedWords(), $input->topics, $input->complaintCategories, $input->praiseCategories, $input->businessCategories, $input->groundedReviewTerms, $input->safeBusinessTerms, $input->seoTerms, $this->flattenStringValues($input->reviewHighlights), $this->flattenStringValues($input->reviewAspects));

        $normalizedText = $this->normalizedWordsText(implode(' ', array_filter($values, fn (mixed $value): bool => is_scalar($value) && filled((string) $value))));
        $words = $this->wordSet($normalizedText);
        $stems = [];

        foreach (array_keys($words) as $word) {
            $stems[$this->simpleStem($word)] = true;
        }

        return [
            'normalized_text' => $normalizedText,
            'words' => $words,
            'stems' => $stems,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<int, string>
     */
    private function flattenStringValues(array $values): array
    {
        $strings = [];

        foreach ($values as $key => $value) {
            $normalizedKey = str((string) $key)->lower()->toString();

            if (in_array($normalizedKey, [
                'authorization',
                'auth',
                'api_key',
                'access_token',
                'refresh_token',
                'cookie',
                'cookies',
                'session',
                'session_id',
                'csrf',
                'csrf_token',
                'token',
                'password',
                'credentials',
                'profile_url',
                'profile_image_url',
                'reviewer_profile_url',
                'reviewer_profile_image_url',
                'image_url',
                'image_urls',
                'images',
                'url',
                'urls',
                'xpath',
                'raw_payload',
                'payload_json',
                'provider_raw_payloads',
            ], true)) {
                continue;
            }

            if (is_array($value)) {
                $strings = array_merge($strings, $this->flattenStringValues($value));

                continue;
            }

            if (is_scalar($value) && filled((string) $value)) {
                $strings[] = (string) $value;
            }
        }

        return $strings;
    }

    private function containsTerm(string $text, string $term): bool
    {
        $pattern = '/\b'.str_replace('\ ', '\s+', preg_quote($term, '/')).'\b/i';

        return preg_match($pattern, $text) === 1;
    }

    /**
     * @return array<int, string>
     */
    private function genericAllowedWords(): array
    {
        return [
            'appreciate',
            'experience',
            'feedback',
            'glad',
            'happy',
            'review',
            'share',
            'sharing',
            'team',
            'thank',
            'thanks',
            'visit',
        ];
    }

    /**
     * @return array<string, array{triggers: array<int, string>, terms: array<int, string>}>
     */
    private function categorySynonymMap(): array
    {
        return [
            'hospitality' => [
                'triggers' => ['hotel', 'motel', 'inn', 'resort', 'lodging', 'hospitality'],
                'terms' => ['hotel', 'stay', 'room', 'rooms', 'check in', 'check-in', 'guest', 'guests', 'breakfast', 'view', 'views', 'lobby'],
            ],
            'restaurant' => [
                'triggers' => ['restaurant', 'cafe', 'diner', 'bistro', 'eatery', 'food', 'pizza', 'sushi', 'grill', 'bakery'],
                'terms' => ['food', 'meal', 'menu', 'service', 'dinner', 'lunch', 'brunch', 'breakfast', 'table', 'reservation', 'reservations'],
            ],
            'bar_nightlife' => [
                'triggers' => ['bar', 'pub', 'nightlife', 'lounge', 'club', 'tavern', 'cocktail'],
                'terms' => ['drink', 'drinks', 'cocktail', 'cocktails', 'music', 'atmosphere', 'lounge', 'bar', 'bartender', 'skyline', 'view', 'views', 'rooftop'],
            ],
            'healthcare_dental' => [
                'triggers' => ['dentist', 'dental', 'clinic', 'medical', 'healthcare', 'doctor', 'orthodontist', 'chiropractor', 'therapy'],
                'terms' => ['appointment', 'appointments', 'care', 'staff', 'hygienist', 'cleaning', 'treatment', 'patient', 'patients', 'pain', 'dentist', 'clinic'],
            ],
            'fitness' => [
                'triggers' => ['gym', 'fitness', 'training', 'trainer', 'yoga', 'pilates', 'workout'],
                'terms' => ['trainer', 'trainers', 'class', 'classes', 'equipment', 'workout', 'membership', 'gym', 'fitness'],
            ],
            'salon_spa' => [
                'triggers' => ['salon', 'spa', 'hair', 'beauty', 'massage', 'barber', 'nail'],
                'terms' => ['stylist', 'haircut', 'color', 'massage', 'appointment', 'appointments', 'hair', 'nails', 'service'],
            ],
            'retail' => [
                'triggers' => ['store', 'shop', 'retail', 'boutique', 'market', 'pharmacy'],
                'terms' => ['product', 'products', 'store', 'selection', 'checkout', 'staff', 'shopping'],
            ],
            'home_services' => [
                'triggers' => ['plumber', 'plumbing', 'electrician', 'hvac', 'roofing', 'repair', 'installation', 'contractor', 'cleaning service', 'home service'],
                'terms' => ['technician', 'repair', 'installation', 'appointment', 'appointments', 'service', 'home', 'project'],
            ],
            'agency_services' => [
                'triggers' => ['agency', 'marketing', 'consulting', 'accounting', 'law firm', 'professional service'],
                'terms' => ['team', 'project', 'service', 'consultation', 'support', 'communication'],
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function allCategoryMappedTerms(): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn (array $config): array => $config['terms'],
            array_values($this->categorySynonymMap()),
        ))));
    }

    /**
     * @return array<string, true>
     */
    private function activeCategoryTerms(ReviewReplyGenerationInput $input): array
    {
        $source = $this->normalizedWordsText(implode(' ', array_filter(array_merge(
            [$input->businessName, $input->locationName],
            $input->businessCategories,
            $input->safeBusinessTerms,
        ), fn (mixed $value): bool => is_scalar($value) && filled((string) $value))));
        $terms = [];

        foreach ($this->categorySynonymMap() as $config) {
            $isActive = collect($config['triggers'])->contains(
                fn (string $trigger): bool => str_contains($source, $this->normalizedWordsText($trigger)),
            );

            if (! $isActive) {
                continue;
            }

            foreach ($config['terms'] as $term) {
                $terms[$this->termKey($term)] = true;
            }
        }

        return $terms;
    }

    private function termKey(string $term): string
    {
        return trim($this->normalizedWordsText($term));
    }

    /**
     * @param  array{normalized_text: string, words: array<string, bool>, stems: array<string, bool>}  $allowedContext
     */
    private function termIsAllowedByContext(string $term, array $allowedContext): bool
    {
        $normalizedTerm = $this->normalizedWordsText($term);

        if ($normalizedTerm === '') {
            return false;
        }

        if (str_contains($allowedContext['normalized_text'], $normalizedTerm)) {
            return true;
        }

        $termWords = array_keys($this->wordSet($normalizedTerm));

        if (count($termWords) === 0) {
            return false;
        }

        foreach ($termWords as $word) {
            if (
                ! isset($allowedContext['words'][$word])
                && ! isset($allowedContext['stems'][$this->simpleStem($word)])
            ) {
                return false;
            }
        }

        return true;
    }

    private function normalizedWordsText(string $value): string
    {
        $value = mb_strtolower($value);
        $value = Str::of($value)
            ->replace('_', ' ')
            ->replaceMatches('/https?:\/\/\S+/i', ' ')
            ->replaceMatches('/[^\p{L}\p{N}]+/u', ' ')
            ->squish()
            ->toString();

        return $value === '' ? '' : ' '.$value.' ';
    }

    /**
     * @return array<string, bool>
     */
    private function wordSet(string $value): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $value, $matches);

        return array_fill_keys($matches[0] ?? [], true);
    }

    private function simpleStem(string $word): string
    {
        if (mb_strlen($word) > 3 && str_ends_with($word, 's')) {
            return mb_substr($word, 0, -1);
        }

        return $word;
    }

    /**
     * @param  array<int, array{label: string, value: int|string}>  $reviewAspects
     * @return array{all: array<int, string>, positive: array<int, string>, negative: array<int, string>, grounding_text: string, highlight_text: string}
     */
    private function supportedReplyDetails(Review $review, ?ReviewAnalysisResult $analysisResult, ?string $textUsedForReply = null, array $reviewAspects = []): array
    {
        $groundingText = $this->normalizedWordsText($textUsedForReply ?? $this->reviewReplyLanguageResolver->resolve($review, $analysisResult)->textUsedForReply);
        $highlightText = $this->normalizedWordsText(implode(' ', $this->flattenStringValues($analysisResult?->review_highlights ?? [])));
        $aspectLabels = array_column($reviewAspects, 'label');
        $positiveAspectLabels = collect($reviewAspects)
            ->filter(fn (array $aspect): bool => is_int($aspect['value']) && $aspect['value'] >= 4)
            ->pluck('label')
            ->all();
        $negativeAspectLabels = collect($reviewAspects)
            ->filter(fn (array $aspect): bool => is_int($aspect['value']) && $aspect['value'] <= 3)
            ->pluck('label')
            ->all();
        $positive = array_merge(
            $positiveAspectLabels,
            $this->highlightTermsByAssessment($analysisResult?->review_highlights ?? [], ['positive']),
            $this->filterGroundedReplyTerms($analysisResult?->praise_categories ?? [], $groundingText, $highlightText),
            $this->filterGroundedReplyTerms($analysisResult?->topics ?? [], $groundingText, $highlightText),
        );
        $negative = array_merge(
            $negativeAspectLabels,
            $this->highlightTermsByAssessment($analysisResult?->review_highlights ?? [], ['negative', 'mixed']),
            $this->filterGroundedReplyTerms($analysisResult?->complaint_categories ?? [], $groundingText, $highlightText),
            (($analysisResult?->sentiment ?? $review->sentiment) === 'negative' || in_array($analysisResult?->risk_level, ['medium', 'high', 'critical'], true))
                ? $this->filterGroundedReplyTerms($analysisResult?->topics ?? [], $groundingText, $highlightText)
                : [],
        );
        $all = array_merge(
            $aspectLabels,
            $positive,
            $negative,
            $this->filterGroundedReplyTerms(
                $this->highlightTermsByAssessment($analysisResult?->review_highlights ?? [], ['positive', 'negative', 'mixed']),
                $groundingText,
                $highlightText,
                false,
            ),
        );

        return [
            'all' => $this->uniqueReplyTerms($all),
            'positive' => $this->uniqueReplyTerms($positive),
            'negative' => $this->uniqueReplyTerms($negative),
            'grounding_text' => $groundingText,
            'highlight_text' => $highlightText,
        ];
    }

    /**
     * @param  array<int, array{label: string, value: int|string}>  $reviewAspects
     * @return array<int, string>
     */
    /**
     * Extracts positive and improvement highlights from review text.
     *
     * @return array{positive: array<int, string>, improvement: array<int, string>, neutral: array<int, string>}
     */
    private function extractReviewTextHighlights(string $text, array $reviewAspects): array
    {
        if (blank($text)) {
            return ['positive' => [], 'improvement' => [], 'neutral' => []];
        }

        $positive = [];
        $improvement = [];

        $positiveSignals = [
            '/(?:loved|love|enjoyed|enjoy|great|excellent|amazing|fantastic|wonderful|delicious|best|beautiful|perfect|recommend|priceless|hit|gem|favorite|favourite|outstanding|incredible|superb|impressive|lovely|tasty|fresh|cannot wait|can\'t wait|will be back|must try|must visit|hidden gem|blown away|exceeded|worth|definitely|absolutely|phenomenal|exceptional|spectacular|divine|heavenly|nice|stunning|friendly)/i',
            '/(?:(?:was|were|is|are)\s+(?:so\s+)?(?:good|great|amazing|excellent|fantastic|fabulous|delicious|perfect|wonderful|beautiful|incredible))/i',
            '/(?:(?:nice|beautiful|stunning|great|lovely|excellent|gorgeous|amazing)\s+(?:views?|view|rooftop|food|staff|service|atmosphere|location))/i',
        ];

        $improvementSignals = [
            '/(?:disappointed|disappointing|terrible|awful|horrible|worst|poor|bland|dry|overcooked|undercooked|tasteless|flavorless|flavourless|cold|stale|soggy|greasy|burnt|burned|tough|chewy|inedible|unpleasant|mediocre|underwhelming|overpriced|overrated|subpar|sub-par|lacked|lacking|needed|needs|should have|wish|wished|unfortunately|sadly|regrettably)/i',
            '/(?:(?:was|were|is|are)\s+(?:so\s+)?(?:bad|terrible|awful|horrible|poor|disgusting|gross|nasty|inedible|disappointing|underwhelming))/i',
        ];

        $sentences = preg_split('/(?<=[.!?])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if (mb_strlen($sentence) < 8) {
                continue;
            }

            $isPositive = false;
            foreach ($positiveSignals as $pattern) {
                if (preg_match($pattern, $sentence) === 1) {
                    $isPositive = true;
                    break;
                }
            }

            $isImprovement = false;
            foreach ($improvementSignals as $pattern) {
                if (preg_match($pattern, $sentence) === 1) {
                    $isImprovement = true;
                    break;
                }
            }

            if ($isPositive && ! $isImprovement) {
                $positive[] = $sentence;
            } elseif ($isImprovement && ! $isPositive) {
                $improvement[] = $sentence;
            }
        }

        // Limit to at most 3 each
        $positive = array_slice($positive, 0, 3);
        $improvement = array_slice($improvement, 0, 3);

        return [
            'positive' => $positive,
            'improvement' => $improvement,
            'neutral' => [],
        ];
    }

    private function reviewAspectLabelsUsed(string $draftText, array $reviewAspects): array
    {
        return collect($reviewAspects)
            ->pluck('label')
            ->filter(fn (string $label): bool => $this->aspectLabelAppearsInReply($draftText, $label))
            ->values()
            ->all();
    }

    private function aspectLabelAppearsInReply(string $draftText, string $label): bool
    {
        $normalizedDraft = $this->normalizeAccents(mb_strtolower($draftText));

        foreach ($this->aspectNaturalLanguageTerms($label) as $term) {
            $normalizedTerm = $this->normalizeAccents(mb_strtolower($term));

            if (mb_stripos($normalizedDraft, $normalizedTerm) !== false) {
                return true;
            }
        }

        return false;
    }

    private function normalizeAccents(string $text): string
    {
        $map = [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'ă' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ő' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ű' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
            'ñ' => 'n',
            'ç' => 'c',
            'ș' => 's', 'ş' => 's',
            'ț' => 't', 'ţ' => 't',
            'Á' => 'a', 'À' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a', 'Å' => 'a',
            'Ă' => 'a',
            'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
            'Ó' => 'o', 'Ò' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o', 'Ő' => 'o',
            'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u', 'Ű' => 'u',
            'Ý' => 'y',
            'Ñ' => 'n',
            'Ç' => 'c',
            'Ș' => 's', 'Ş' => 's',
            'Ț' => 't', 'Ţ' => 't',
        ];

        return strtr($text, $map);
    }

    /**
     * @return array<int, string>
     */
    private function aspectNaturalLanguageTerms(string $label): array
    {
        return match ($label) {
            'Atmosphere' => ['atmosferă', 'ambianță', 'priveliște', 'vedere', 'ambiente', 'vistas', 'atmosfera', 'vista', 'ambiance', 'vue', 'atmosfer', 'manzara', 'atmosphere', 'ambiance', 'ambience', 'view', 'vibe', 'setting', 'decor', 'surroundings'],
            'Service' => ['servire', 'serviciu', 'personal', 'ospitalitate', 'servicio', 'atención', 'servizio', 'personale', 'camerieri', 'atendimento', 'serviço', 'equipe', 'personnel', 'accueil', 'hizmet', 'service', 'staff', 'server', 'waitstaff', 'waiter', 'waitress', 'bartender', 'host', 'hostess'],
            'Food' => ['mâncare', 'preparate', 'bucătărie', 'comida', 'cocina', 'platos', 'cibo', 'cucina', 'piatti', 'pratos', 'nourriture', 'cuisine', 'plats', 'yemek', 'mutfak', 'food', 'dish', 'dishes', 'meal', 'cuisine', 'taste', 'flavor', 'flavors', 'menu', 'plate', 'cooking', 'kitchen'],
            'Noise level' => ['noise', 'quiet', 'loud', 'noisy', 'sound'],
            'Price per person' => ['price', 'pricing', 'prices', 'cost', 'affordable', 'expensive', 'reasonable', 'value'],
            'Wait time' => ['wait', 'waited', 'waiting', 'delay', 'delayed', 'timely', 'quick', 'slow'],
            'Parking' => ['parking', 'park', 'parked', 'garage', 'valet'],
            'Parking options' => ['parking', 'park', 'parked', 'garage', 'valet'],
            'Parking space' => ['parking', 'park', 'parked', 'garage', 'valet'],
            'Kid friendliness' => ['kid', 'kids', 'child', 'children', 'family', 'families'],
            'Wheelchair accessibility' => ['wheelchair', 'accessible', 'accessibility', 'ramp'],
            'Dietary restrictions' => ['dietary', 'diet', 'vegetarian', 'vegan', 'gluten', 'allergy', 'allergies', 'allergen'],
            'Vegetarian offerings' => ['vegetarian', 'vegan', 'plant-based'],
            'Recommended dishes' => ['recommended', 'recommend', 'popular', 'specialty', 'signature'],
            'Group size' => ['group', 'party', 'large', 'reservation'],
            'Recommendation' => ['recommend', 'recommended', 'recommendation', 'suggest'],
            default => [strtolower($label)],
        };
    }

    /**
     * @param  array<int, mixed>  $terms
     * @return array<int, string>
     */
    private function filterGroundedReplyTerms(array $terms, string $groundingText, string $highlightText, bool $requireGrounding = true): array
    {
        $filtered = [];

        foreach ($terms as $term) {
            $cleaned = $this->cleanReplyDetailTerm(is_scalar($term) ? (string) $term : null);

            if ($cleaned === null) {
                continue;
            }

            if ($requireGrounding && ! $this->replyTermIsGrounded($cleaned, $groundingText, $highlightText)) {
                continue;
            }

            $filtered[] = $cleaned;
        }

        return $this->uniqueReplyTerms($filtered);
    }

    /**
     * @param  array<int|string, mixed>  $highlights
     * @param  array<int, string>  $assessments
     * @return array<int, string>
     */
    private function highlightTermsByAssessment(array $highlights, array $assessments): array
    {
        $terms = [];

        foreach ($highlights as $highlight) {
            if (! is_array($highlight)) {
                continue;
            }

            $assessment = isset($highlight['assessment']) ? mb_strtolower((string) $highlight['assessment']) : null;

            if ($assessment === null || ! in_array($assessment, $assessments, true)) {
                continue;
            }

            foreach (['feature', 'topic', 'category'] as $key) {
                $cleaned = $this->cleanReplyDetailTerm(isset($highlight[$key]) ? (string) $highlight[$key] : null);

                if ($cleaned !== null) {
                    $terms[] = $cleaned;
                }
            }
        }

        return $this->uniqueReplyTerms($terms);
    }

    private function cleanReplyDetailTerm(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $term = str($value)
            ->replace('_', ' ')
            ->replaceMatches('/https?:\/\/\S+/i', '')
            ->replaceMatches('/[^\p{L}\p{N}& \'-]/u', ' ')
            ->squish()
            ->toString();

        preg_match_all('/[\p{L}\p{N}]+/u', $term, $matches);

        if (! filled($term) || count($matches[0] ?? []) > 4) {
            return null;
        }

        $lower = mb_strtolower($term);

        if (in_array($lower, $this->genericReplyDetailTerms, true) || str_contains($lower, 'profile') || str_contains($lower, 'token')) {
            return null;
        }

        return $term;
    }

    private function replyTermIsGrounded(string $term, string $groundingText, string $highlightText): bool
    {
        $normalizedTerm = $this->normalizedWordsText($term);

        if ($normalizedTerm === '') {
            return false;
        }

        if (str_contains($groundingText, $normalizedTerm) || str_contains($highlightText, $normalizedTerm)) {
            return true;
        }

        $termWords = array_keys($this->wordSet($normalizedTerm));
        $groundingWords = $this->wordSet($groundingText.' '.$highlightText);

        foreach ($termWords as $termWord) {
            if (! isset($groundingWords[$termWord])) {
                return false;
            }
        }

        return $termWords !== [];
    }

    /**
     * @param  array<int, string>  $terms
     * @return array<int, string>
     */
    private function uniqueReplyTerms(array $terms): array
    {
        $unique = [];

        foreach ($terms as $term) {
            $key = mb_strtolower(trim($term));

            if ($key === '' || array_key_exists($key, $unique)) {
                continue;
            }

            $unique[$key] = $term;
        }

        return array_values($unique);
    }

    /**
     * @param  array<int, string>  $positiveDetails
     * @param  array<int, string>  $negativeDetails
     */
    private function reviewMode(Review $review, ?ReviewAnalysisResult $analysisResult, bool $hasWrittenReview, array $positiveDetails, array $negativeDetails): string
    {
        if (! $hasWrittenReview) {
            return (int) ($review->rating ?? 0) >= 4 ? 'rating_only_positive' : 'rating_only_negative';
        }

        if ($positiveDetails !== [] && $negativeDetails !== [] && (int) ($review->rating ?? 0) >= 3) {
            return 'mixed_written';
        }

        if (($analysisResult?->sentiment ?? $review->sentiment) === 'positive' || (int) ($review->rating ?? 0) >= 4) {
            return 'positive_written';
        }

        return 'negative_written';
    }

    /**
     * @param  array{business_name: ?string, city: ?string, state: ?string, country: ?string, business_categories: array<int, string>, grounded_review_terms: array<int, string>, safe_business_terms: array<int, string>, seo_terms: array<int, string>}  $seoContext
     * @return array<int, string>
     */
    private function preserveTerms(Review $review, array $seoContext): array
    {
        return $this->uniqueReplyTerms(array_values(array_filter([
            $review->location?->name,
            $seoContext['business_name'],
            $seoContext['city'],
            $seoContext['state'],
            $seoContext['country'],
        ], fn (?string $value): bool => filled($value))));
    }

    /**
     * @param  array{unsupported_terms: array<int, string>, seo_terms_used: array<int, string>, soft_unsupported_terms: array<int, string>, grounding_warnings: array<int, string>}  $groundingDiagnostics
     * @return array<int, string>
     */
    private function qualityFailures(string $draftText, Review $review, ReviewReplyGenerationInput $input, array $groundingDiagnostics): array
    {
        return $this->qualityEvaluation($draftText, $review, $input, $groundingDiagnostics)->reasons;
    }

    /**
     * @param  array{unsupported_terms: array<int, string>, seo_terms_used: array<int, string>, soft_unsupported_terms: array<int, string>, grounding_warnings: array<int, string>}  $groundingDiagnostics
     */
    private function qualityEvaluation(string $draftText, Review $review, ReviewReplyGenerationInput $input, array $groundingDiagnostics): ReviewReplyQualityEvaluation
    {
        return $this->reviewReplyQualityEvaluator->evaluate($review, $draftText, $input, [
            'unsupported_terms' => $groundingDiagnostics['unsupported_terms'],
            'soft_unsupported_terms' => $groundingDiagnostics['soft_unsupported_terms'],
            'grounding_warnings' => $groundingDiagnostics['grounding_warnings'],
            'near_duplicate' => $this->isNearDuplicateForTenantLanguage($draftText, $review),
            'repetitive_opening' => $this->repeatsRecentOpening($draftText, $review),
            'repetitive_closing' => $this->repeatsRecentClosing($draftText, $review),
            'broken_diacritics' => $this->hasDiacriticsPreservationIssue($draftText, $input->preserveTerms),
            'language_issue' => $this->hasLanguageMismatch($draftText, $input),
            'compensation_allowed' => false,
        ]);
    }

    /**
     * @param  array<int, string>  $preserveTerms
     */
    private function hasDiacriticsPreservationIssue(string $draftText, array $preserveTerms): bool
    {
        foreach ($preserveTerms as $term) {
            if (Str::ascii($term) === $term) {
                continue;
            }

            if (stripos($draftText, $term) !== false) {
                continue;
            }

            if (stripos($draftText, Str::ascii($term)) !== false) {
                return true;
            }
        }

        return false;
    }

    private function hasLanguageMismatch(string $draftText, ReviewReplyGenerationInput $input): bool
    {
        $expectedLanguage = $this->reviewReplyLanguageResolver->normalizeLocale($input->language ?? $input->originalLanguage);
        $detectedLanguage = $this->reviewReplyLanguageResolver->detectDominantLanguage($draftText);

        if ($expectedLanguage === null) {
            return false;
        }

        if ($detectedLanguage !== null && $expectedLanguage !== $detectedLanguage) {
            return true;
        }

        return $this->replyHasWrongLanguageOpening($draftText, $expectedLanguage);
    }

    private function replyHasWrongLanguageOpening(string $draftText, string $expectedLanguage): bool
    {
        $lower = Str::lower(trim($draftText));

        if ($expectedLanguage !== 'ro' && preg_match('/\b(mul[țt]umim|mul[țt]umesc|v[ăa] mul[țt]umim)\b/ui', $lower) === 1) {
            return true;
        }

        if ($expectedLanguage !== 'it' && preg_match('/\b(grazie|grazie mille)\b/ui', $lower) === 1) {
            return true;
        }

        if ($expectedLanguage !== 'fr' && preg_match('/\b(merci|merci beaucoup)\b/ui', $lower) === 1) {
            return true;
        }

        if ($expectedLanguage !== 'pt' && preg_match('/\b(obrigad[oa]|obrigad[oa] pela|muito obrigad[oa])\b/ui', $lower) === 1) {
            return true;
        }

        if ($expectedLanguage !== 'es' && preg_match('/\b(gracias|muchas gracias)\b/ui', $lower) === 1) {
            return true;
        }

        if ($expectedLanguage !== 'de' && preg_match('/\b(danke|vielen dank|danke schön)\b/ui', $lower) === 1) {
            return true;
        }

        return false;
    }

    private function hasHardFallbackFailure(ReviewReplyQualityEvaluation $qualityEvaluation): bool
    {
        return array_intersect($qualityEvaluation->reasons, [
            'empty_useless_reply',
            'language_mismatch',
            'broken_diacritics',
            'unsupported_topics',
            'contains_needs_approval',
            'asks_for_review_change',
            'offers_compensation',
            'unsafe_follow_up_claim',
            'unsafe_promotional_claim',
            'invented_topic',
            'rating_only_invented_details',
            'keyword_stuffing',
        ]) !== [];
    }

    private function normalizedDuplicateText(string $value): string
    {
        return trim((string) preg_replace('/s+/', ' ', preg_replace('/[^p{L}p{N}]+/u', ' ', mb_strtolower($value)) ?? ''));
    }

    private function repeatsRecentOpening(string $draftText, Review $review): bool
    {
        $opening = $this->normalizedReplyFragment(Str::before($draftText, '.'));

        if ($opening === '') {
            return false;
        }

        return $this->recentReplyFragments($review, 'opening')->filter(fn (string $fragment): bool => $fragment === $opening)->count() >= 2;
    }

    private function repeatsRecentClosing(string $draftText, Review $review): bool
    {
        $closing = $this->normalizedReplyFragment(Str::afterLast($draftText, '.'));

        if ($closing === '') {
            return false;
        }

        return $this->recentReplyFragments($review, 'closing')->filter(fn (string $fragment): bool => $fragment === $closing)->count() >= 2;
    }

    private function normalizedReplyFragment(string $fragment): string
    {
        return trim((string) preg_replace('/s+/', ' ', preg_replace('/[^p{L}p{N}]+/u', ' ', mb_strtolower($fragment)) ?? ''));
    }

    private function recentReplyFragments(Review $review, string $segment)
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->where('review_id', '!=', $review->id)
            ->latest('id')
            ->limit(12)
            ->pluck('draft_text')
            ->map(function (?string $draftText) use ($segment): string {
                $draftText = (string) $draftText;
                $fragment = $segment === 'opening' ? Str::before($draftText, '.') : Str::afterLast($draftText, '.');

                return $this->normalizedReplyFragment($fragment);
            })
            ->filter();
    }

    private function isNearDuplicateForTenantLanguage(string $draftText, Review $review): bool
    {
        $normalizedCurrent = $this->normalizedDuplicateText($draftText);

        if ($normalizedCurrent === '') {
            return false;
        }

        foreach ($this->forbiddenRecentReplies($review) as $recentDraft) {
            $normalizedRecent = $this->normalizedDuplicateText((string) $recentDraft);

            if ($normalizedRecent === '') {
                continue;
            }

            similar_text($normalizedCurrent, $normalizedRecent, $percent);

            if ($percent >= 92.0) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private function forbiddenRecentReplies(Review $review): array
    {
        $persistedReplies = ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', '!=', $review->id)
            ->whereHas('review', fn ($q) => $q->where('has_owner_answer', false)
                ->where('is_answered', false)
                ->whereNull('owner_answer')
                ->whereNull('owner_reply_text'))
            ->latest('updated_at')
            ->latest('id')
            ->limit(30)
            ->pluck('draft_text')
            ->filter(fn (?string $reply): bool => filled($reply))
            ->all();
        $locationKey = $this->locationRunKey((int) $review->tenant_id, (int) $review->location_id);
        $tenantKey = $this->tenantRunKey((int) $review->tenant_id);
        $batchReplies = array_merge(
            $this->generatedRepliesByLocation[$locationKey] ?? [],
            $this->generatedRepliesByTenant[$tenantKey] ?? []
        );

        return collect([...$persistedReplies, ...$batchReplies])
            ->map(fn (string $reply): string => Str::limit(Str::squish($reply), 180, ''))
            ->unique(fn (string $reply): string => $this->normalizedDuplicateText($reply))
            ->take(-30)
            ->values()
            ->all();
    }

    private function rememberGeneratedReply(Review $review, string $draftText): void
    {
        $locationKey = $this->locationRunKey((int) $review->tenant_id, (int) $review->location_id);
        $this->generatedRepliesByLocation[$locationKey][] = $draftText;
        $this->generatedRepliesByLocation[$locationKey] = array_slice($this->generatedRepliesByLocation[$locationKey], -50);

        $tenantKey = $this->tenantRunKey((int) $review->tenant_id);
        $this->generatedRepliesByTenant[$tenantKey][] = $draftText;
        $this->generatedRepliesByTenant[$tenantKey] = array_slice($this->generatedRepliesByTenant[$tenantKey], -100);
    }

    private function locationRunKey(int $tenantId, int $locationId): string
    {
        return $tenantId.':'.$locationId;

    }

    private function tenantRunKey(int $tenantId): string
    {
        return (string) $tenantId;
    }

    /**
     * @param  array<int, string>  $softUnsupportedTerms
     * @param  array<int, string>  $details
     */
    private function safeSimpleFallbackDraft(ReviewReplyGenerationInput $input): string
    {
        $language = strtolower((string) ($input->language ?? $input->originalLanguage ?? 'en'));
        $contactLine = $this->fallbackContactSuffix($input);
        $languageCode = match (true) {
            str_starts_with($language, 'ro') => 'ro',
            str_starts_with($language, 'es') => 'es',
            str_starts_with($language, 'fr') => 'fr',
            str_starts_with($language, 'de') => 'de',
            str_starts_with($language, 'it') => 'it',
            str_starts_with($language, 'pt') => 'pt',
            default => 'en',
        };
        $rating = (int) ($input->rating ?? 0);

        if ($input->requiresHumanEscalation) {
            return match ($languageCode) {
                'ro' => 'Vă mulțumim că ne-ați adus acest lucru la cunoștință. Luăm în serios situația descrisă.'.$contactLine,
                'es' => 'Gracias por informarnos sobre esto. Tomamos en serio la situación descrita.'.$contactLine,
                'fr' => 'Merci de nous avoir informés de cette situation. Nous prenons au sérieux ce qui a été décrit.'.$contactLine,
                'de' => 'Vielen Dank, dass Sie uns darauf aufmerksam gemacht haben. Wir nehmen die beschriebene Situation ernst.'.$contactLine,
                'it' => 'Grazie per averci informato. Prendiamo sul serio la situazione descritta.'.$contactLine,
                'pt' => 'Obrigado por nos informar. Levamos a sério a situação descrita.'.$contactLine,
                default => 'Thank you for bringing this to our attention. We take the situation described seriously.'.$contactLine,
            };
        }

        if (! $input->hasWrittenReview || str_starts_with($input->reviewMode, 'rating_only')) {
            return $this->ratingOnlyFallback($rating, $languageCode);
        }

        if ($input->reviewMode === 'positive_written') {
            return match ($languageCode) {
                'ro' => 'Vă mulțumim pentru feedback-ul minunat. Sperăm să vă revedem curând.',
                'es' => 'Gracias por sus maravillosos comentarios. Esperamos darle la bienvenida de nuevo pronto.',
                'fr' => 'Merci pour ce merveilleux retour. Nous espérons vous accueillir à nouveau bientôt.',
                'de' => 'Vielen Dank für das wunderbare Feedback. Wir hoffen, Sie bald wieder begrüßen zu dürfen.',
                'it' => 'Grazie per il meraviglioso feedback. Speriamo di darti il benvenuto di nuovo presto.',
                'pt' => 'Obrigado pelo feedback maravilhoso. Esperamos recebê-lo novamente em breve.',
                default => 'Thank you for the wonderful feedback. We hope to welcome you back soon.',
            };
        }

        if ($input->reviewMode === 'mixed_written') {
            return match ($languageCode) {
                'ro' => 'Vă mulțumim pentru feedback. Ne pare rău că alte aspecte nu s-au ridicat la nivelul așteptărilor.'.$contactLine,
                'es' => 'Gracias por sus comentarios. Lamentamos que otros aspectos no hayan estado a la altura.'.$contactLine,
                'fr' => 'Merci pour votre retour. Nous sommes désolés que d\'autres aspects n\'aient pas été à la hauteur.'.$contactLine,
                'de' => 'Vielen Dank für Ihr Feedback. Es tut uns leid, dass andere Aspekte nicht überzeugt haben.'.$contactLine,
                'it' => 'Grazie per il feedback. Ci dispiace che altri aspetti non siano stati all\'altezza.'.$contactLine,
                'pt' => 'Obrigado pelo feedback. Lamentamos que outros aspetos não tenham estado à altura.'.$contactLine,
                default => 'Thank you for sharing your feedback. We\'re sorry other parts fell short.'.$contactLine,
            };
        }

        return match ($languageCode) {
            'ro' => 'Vă mulțumim pentru feedback. Ne pare rău că experiența nu s-a ridicat la nivelul așteptărilor și luăm în serios această sesizare.'.$contactLine,
            'es' => 'Gracias por compartir sus comentarios. Lamentamos que la experiencia no haya cumplido con las expectativas y tomamos esta inquietud en serio.'.$contactLine,
            'fr' => 'Merci pour votre retour. Nous sommes désolés que l\'expérience n\'ait pas répondu aux attentes et nous prenons cette préoccupation au sérieux.'.$contactLine,
            'de' => 'Vielen Dank für Ihr Feedback. Es tut uns leid, dass die Erfahrung nicht den Erwartungen entsprochen hat, und wir nehmen dieses Anliegen ernst.'.$contactLine,
            'it' => 'Grazie per il feedback. Ci dispiace che l\'esperienza non sia stata all\'altezza delle aspettative e prendiamo sul serio questa segnalazione.'.$contactLine,
            'pt' => 'Obrigado pelo feedback. Lamentamos que a experiência não tenha correspondido às expectativas e levamos esta preocupação a sério.'.$contactLine,
            default => 'Thank you for sharing your feedback. We\'re sorry your experience did not meet the standard we aim to provide, and we take concerns like this seriously.'.$contactLine,
        };
    }

    /**
     * Build a localized contact suffix for fallback drafts.
     * Returns empty string when offline resolution is disabled.
     */
    private function fallbackContactSuffix(ReviewReplyGenerationInput $input): string
    {
        if (! filled($input->publicContactMethod)) {
            return '';
        }

        $languageCode = str_starts_with((string) ($input->language ?? ''), 'ro') ? 'ro'
            : (str_starts_with((string) ($input->language ?? ''), 'es') ? 'es'
            : (str_starts_with((string) ($input->language ?? ''), 'fr') ? 'fr'
            : (str_starts_with((string) ($input->language ?? ''), 'de') ? 'de'
            : (str_starts_with((string) ($input->language ?? ''), 'it') ? 'it'
            : (str_starts_with((string) ($input->language ?? ''), 'pt') ? 'pt'
            : 'en')))));

        return match ($languageCode) {
            'ro' => ' Vă rugăm să contactați echipa noastră de management la '.$input->publicContactMethod.' pentru a discuta direct.',
            'es' => ' Por favor, contacte a nuestro equipo de gestión en '.$input->publicContactMethod.' para hablar directamente.',
            'fr' => ' Veuillez contacter notre équipe de direction à '.$input->publicContactMethod.' pour en discuter directement.',
            'de' => ' Bitte kontaktieren Sie unser Management-Team unter '.$input->publicContactMethod.', um direkt zu sprechen.',
            'it' => ' Contatta il nostro team di gestione a '.$input->publicContactMethod.' per parlarne direttamente.',
            'pt' => ' Entre em contacto com a nossa equipa de gestão em '.$input->publicContactMethod.' para falar diretamente.',
            default => ' Please contact our management team at '.$input->publicContactMethod.' to follow up directly.',
        };
    }

    /**
     * @param  array<int, string>  $labels  Canonical aspect labels (Food, Service, Atmosphere).
     * @return array<int, string> Localized aspect display labels.
     */
    private function localizedAspectLabels(array $labels, string $languageCode): array
    {
        $map = [
            'Food' => [
                'en' => 'food',
                'ro' => 'mâncarea',
                'es' => 'la comida',
                'it' => 'il cibo',
                'pt' => 'a comida',
                'fr' => 'la cuisine',
                'de' => 'das Essen',
                'tr' => 'yemekler',
            ],
            'Service' => [
                'en' => 'service',
                'ro' => 'servirea',
                'es' => 'el servicio',
                'it' => 'il servizio',
                'pt' => 'o atendimento',
                'fr' => 'le service',
                'de' => 'der Service',
                'tr' => 'hizmet',
            ],
            'Atmosphere' => [
                'en' => 'atmosphere',
                'ro' => 'atmosfera',
                'es' => 'el ambiente',
                'it' => "l'atmosfera",
                'pt' => 'o ambiente',
                'fr' => "l'ambiance",
                'de' => 'die Atmosphäre',
                'tr' => 'atmosfer',
            ],
        ];

        $lang = match ($languageCode) {
            'ro', 'es', 'it', 'pt', 'fr', 'de', 'tr' => $languageCode,
            default => 'en',
        };

        return array_values(array_filter(array_map(
            fn (string $label): ?string => $map[$label][$lang] ?? $map[$label]['en'] ?? null,
            $labels,
        )));
    }

    private function joinNaturalDetails(array $details, string $language): ?string
    {
        $details = array_values(array_unique(array_filter(array_map(
            fn (string $detail): string => trim($detail),
            $details,
        ))));

        if ($details === []) {
            return null;
        }

        if (count($details) === 1) {
            return $details[0];
        }

        $conjunction = match ($language) {
            'ro' => 'și',
            'es' => 'y',
            'fr' => 'et',
            'it' => 'e',
            'pt' => 'e',
            'de' => 'und',
            'tr' => 've',
            default => 'and',
        };

        if (in_array($language, ['en', 'ro', 'es'], true)) {
            return implode(', ', array_slice($details, 0, -1)).', '.$conjunction.' '.$details[array_key_last($details)];
        }

        return implode(', ', array_slice($details, 0, -1)).' '.$conjunction.' '.$details[array_key_last($details)];
    }

    private function ratingOnlyFallback(int $rating, string $languageCode): string
    {
        if ($rating >= 5) {
            return match ($languageCode) {
                'ro' => 'Mulțumim pentru evaluarea de 5 stele. Apreciem mult sprijinul dumneavoastră.',
                'es' => 'Gracias por la calificación de 5 estrellas. Agradecemos mucho su apoyo.',
                'fr' => 'Merci pour cette note de 5 étoiles. Nous apprécions beaucoup votre soutien.',
                'de' => 'Vielen Dank für die 5-Sterne-Bewertung. Wir wissen Ihre Unterstützung sehr zu schätzen.',
                'it' => 'Grazie per la valutazione di 5 stelle. Apprezziamo molto il tuo supporto.',
                'pt' => 'Obrigado pela avaliação de 5 estrelas. Agradecemos muito o seu apoio.',
                default => 'Thank you for the 5-star rating. We really appreciate it.',
            };
        }

        if ($rating === 4) {
            return match ($languageCode) {
                'ro' => 'Mulțumim pentru evaluarea de 4 stele. Apreciem feedbackul dumneavoastră.',
                'es' => 'Gracias por la calificación de 4 estrellas. Agradecemos sus comentarios.',
                'fr' => 'Merci pour cette note de 4 étoiles. Nous apprécions votre retour.',
                'de' => 'Vielen Dank für die 4-Sterne-Bewertung. Wir schätzen Ihr Feedback.',
                'it' => 'Grazie per la valutazione di 4 stelle. Apprezziamo il tuo feedback.',
                'pt' => 'Obrigado pela avaliação de 4 estrelas. Agradecemos o seu feedback.',
                default => 'Thank you for the 4-star rating. We appreciate your feedback.',
            };
        }

        if ($rating === 3) {
            return match ($languageCode) {
                'ro' => 'Mulțumim pentru evaluare. Apreciem feedbackul dumneavoastră.',
                'es' => 'Gracias por la calificación. Agradecemos sus comentarios.',
                'fr' => 'Merci pour cette note. Nous apprécions votre retour.',
                'de' => 'Vielen Dank für die Bewertung. Wir schätzen Ihr Feedback.',
                'it' => 'Grazie per la valutazione. Apprezziamo il tuo feedback.',
                'pt' => 'Obrigado pela avaliação. Agradecemos o seu feedback.',
                default => "Thank you for the rating. If you're open to sharing more, we'd appreciate the chance to learn what could have been better.",
            };
        }

        return match ($languageCode) {
            'ro' => 'Mulțumim pentru feedback. Dacă doriți să ne oferiți mai multe detalii, ne-ar ajuta să înțelegem mai bine ce s-a întâmplat.',
            'es' => 'Gracias por sus comentarios. Si desea compartir más detalles, agradeceríamos la oportunidad de entender mejor lo ocurrido.',
            'fr' => 'Merci pour votre retour. Si vous souhaitez partager plus de détails, nous apprécierions l’occasion de mieux comprendre ce qui s’est passé.',
            'de' => 'Vielen Dank für Ihr Feedback. Wenn Sie weitere Details teilen möchten, würden wir gern besser verstehen, was passiert ist.',
            'it' => 'Grazie per il feedback. Se vuoi condividere più dettagli, apprezzeremmo l’occasione di capire meglio cosa è successo.',
            'pt' => 'Obrigado pelo feedback. Se quiser compartilhar mais detalhes, agradeceríamos a oportunidade de entender melhor o que aconteceu.',
            default => "Thank you for the rating. If you're open to sharing more details, we'd appreciate the chance to understand what happened.",
        };
    }

    /**
     * @return array<int, string>
     */
    private function aspectAwareFallbackVariants(string $languageCode, int $rating, string $labelList, bool $isLowRating): array
    {
        if ($isLowRating) {
            return match ($languageCode) {
                'ro' => [
                    'Vă mulțumim pentru evaluare. Ne pare rău că '.$labelList.' nu au fost pe măsura așteptărilor.',
                    'Vă mulțumim pentru feedback. Ne pare rău că '.$labelList.' nu v-au mulțumit.',
                    'Apreciem evaluarea. Ne pare rău că '.$labelList.' nu au fost la nivelul așteptat.',
                ],
                'es' => [
                    'Gracias por la calificación. Lamentamos que '.mb_strtolower($labelList).' no hayan cumplido con las expectativas.',
                ],
                'fr' => [
                    'Merci pour cette note. Nous sommes désolés que '.mb_strtolower($labelList).' n\'aient pas été à la hauteur.',
                ],
                'it' => [
                    'Grazie per la valutazione. Ci dispiace che '.mb_strtolower($labelList).' non siano stati all\'altezza delle aspettative.',
                ],
                'pt' => [
                    'Obrigado pela avaliação. Lamentamos que '.mb_strtolower($labelList).' tenham ficado abaixo das expectativas.',
                ],
                default => [
                    'Thank you for the rating. We\'re sorry the '.$labelList.' fell short.',
                    'Thanks for the rating. We\'re sorry the '.$labelList.' didn\'t meet expectations.',
                    'We appreciate the rating. We\'re sorry to hear the '.$labelList.' weren\'t what you hoped for.',
                    'Thank you for your rating. We regret that the '.$labelList.' fell short.',
                ],
            };
        }

        return match ($languageCode) {
            'ro' => [
                'Vă mulțumim pentru cele '.$rating.' stele! Ne bucurăm că ați apreciat '.$labelList.'.',
                'Apreciem cele '.$rating.' stele! Ne bucurăm că '.$labelList.' au fost pe placul dumneavoastră.',
                'Vă mulțumim pentru evaluare! Ne bucurăm că ați remarcat '.$labelList.'.',
            ],
            'es' => [
                'Gracias por las '.$rating.' estrellas. Nos alegra que '.mb_strtolower($labelList).' hayan sido de su agrado.',
            ],
            'fr' => [
                'Merci pour les '.$rating.' étoiles. Nous sommes ravis que '.mb_strtolower($labelList).' vous aient plu.',
            ],
            'it' => [
                'Grazie per le '.$rating.' stelle. Siamo felici che '.mb_strtolower($labelList).' siano stati di tuo gradimento.',
            ],
            'pt' => [
                'Obrigado pelas '.$rating.' estrelas. Ficamos felizes que '.mb_strtolower($labelList).' tenham agradado.',
            ],
            default => [
                'Thank you for the '.$rating.'-star rating. We\'re glad the '.$labelList.' stood out.',
                'Thanks for the '.$rating.' stars! We\'re glad you enjoyed the '.$labelList.'.',
                'We appreciate the '.$rating.'-star rating. It\'s great to hear the '.$labelList.' impressed.',
                'Thank you for the '.$rating.' stars. We\'re happy the '.$labelList.' were to your liking.',
            ],
        };
    }

    private function ratingOnlyFallbackVariant(ReviewReplyGenerationInput $input): string
    {
        $language = strtolower((string) ($input->language ?? 'en'));
        $rating = (int) ($input->rating ?? 0);
        $languageCode = str_starts_with($language, 'ro') ? 'ro' : substr($language, 0, 2);
        $ratingBucket = match (true) {
            $rating >= 5 => '5',
            $rating === 4 => '4',
            $rating === 3 => '3',
            default => '1-2',
        };

        // Check if safe aspects are available for a more informative fallback
        $safeAspectLabels = array_column($input->reviewAspects, 'label');
        $safeFoodLabels = array_intersect($safeAspectLabels, ['Food', 'Service', 'Atmosphere']);
        $isLowRating = $rating <= 2;
        $tenantKey = $this->tenantRunKey($input->tenantId);
        $locationKey = $this->locationRunKey($input->tenantId, $input->locationId);
        $locationBatchReplies = $this->generatedRepliesByLocation[$locationKey] ?? [];
        $tenantBatchReplies = $this->generatedRepliesByTenant[$tenantKey] ?? [];
        $recentReplies = [...$input->recentReplyHistory, ...$locationBatchReplies, ...$tenantBatchReplies];

        if ($safeFoodLabels !== []) {
            $labelList = $this->joinNaturalDetails($this->localizedAspectLabels(array_values($safeFoodLabels), $languageCode), $languageCode);
            if ($labelList !== null) {
                $aspectVariants = $this->aspectAwareFallbackVariants($languageCode, $rating, $labelList, $isLowRating);
                $poolKey = $locationKey.':'.$languageCode.':'.$ratingBucket.'_aspects';
                $usedAspectVariants = $this->usedRatingOnlyVariantsByPool[$poolKey] ?? [];
                foreach ($aspectVariants as $variant) {
                    $normalizedVariant = $this->normalizedDuplicateText($variant);
                    if (in_array($normalizedVariant, $usedAspectVariants, true)) {
                        continue;
                    }
                    if (collect($recentReplies)->contains(fn (string $recent): bool => $this->textsAreNearDuplicates($variant, $recent))) {
                        continue;
                    }
                    $this->usedRatingOnlyVariantsByPool[$poolKey][] = $normalizedVariant;

                    return $variant;
                }
            }
        }

        $variants = match (true) {
            $languageCode === 'ro' && $rating >= 5 => [
                'Vă mulțumim pentru cele 5 stele!',
                'Apreciem mult evaluarea dumneavoastră!',
                'Apreciem mult cele 5 stele. Vă mulțumim!',
                'Ne bucurăm să primim o evaluare atât de bună!',
                'Cele 5 stele ne bucură enorm. Apreciem!',
                'Mulțumim din suflet pentru cele 5 stele!',
            ],
            $languageCode === 'ro' && $rating === 4 => [
                'Vă mulțumim pentru cele 4 stele!',
                'Apreciem evaluarea de 4 stele. Vă mulțumim!',
                'Mulțumim frumos pentru evaluarea de 4 stele.',
                'Cele 4 stele înseamnă mult pentru noi. Mulțumim!',
                'Vă mulțumim! Apreciem cele 4 stele primite.',
                'Ne bucurăm să primim 4 stele de la dumneavoastră.',
            ],
            $languageCode === 'ro' && $rating === 3 => [
                'Vă mulțumim pentru evaluare și am aprecia mai multe detalii.',
                'Apreciem cele 3 stele. Dacă doriți, ne puteți spune mai multe.',
                'Mulțumim pentru evaluare. Orice detalii suplimentare ne-ar ajuta.',
                'Vă mulțumim pentru cele 3 stele. Am aprecia să aflăm mai multe.',
            ],
            $languageCode === 'ro' => [
                'Vă mulțumim pentru evaluare. Dacă doriți să ne spuneți mai multe, am aprecia ocazia să înțelegem ce s-a întâmplat.',
                'Apreciem evaluarea. Orice detalii suplimentare ne-ar ajuta să înțelegem ce s-a întâmplat.',
                'Mulțumim că v-ați făcut timp să ne evaluați. Dacă doriți, ne puteți spune mai multe.',
                'Vă mulțumim pentru evaluare. Dacă doriți să adăugați mai mult context, am aprecia să îl aflăm.',
                'Vă mulțumim că ne-ați acordat o evaluare. Am aprecia să aflăm mai multe detalii.',
                'Apreciem că ați lăsat o evaluare. Dacă doriți, ne puteți spune ce s-a întâmplat.',
            ],
            str_starts_with($language, 'es') && $rating >= 5 => ['Gracias por las cinco estrellas. Agradecemos su apoyo.', 'Agradecemos mucho la calificación de cinco estrellas.'],
            str_starts_with($language, 'es') && $rating === 4 => ['Gracias por las cuatro estrellas. Agradecemos sus comentarios.'],
            str_starts_with($language, 'fr') && $rating >= 5 => ['Merci pour les cinq étoiles. Votre soutien nous est précieux.', 'Nous vous remercions pour cette note de cinq étoiles.'],
            str_starts_with($language, 'fr') && $rating === 4 => ['Merci pour les quatre étoiles. Nous apprécions votre retour.'],
            str_starts_with($language, 'de') && $rating >= 5 => ['Vielen Dank für die fünf Sterne. Wir schätzen Ihre Unterstützung.', 'Wir freuen uns über die Fünf-Sterne-Bewertung. Vielen Dank.'],
            str_starts_with($language, 'de') && $rating === 4 => ['Vielen Dank für die vier Sterne. Wir schätzen Ihr Feedback.'],
            str_starts_with($language, 'it') && $rating >= 5 => ['Grazie per le cinque stelle. Apprezziamo il tuo supporto.', 'Siamo grati per la valutazione di cinque stelle.'],
            str_starts_with($language, 'it') && $rating === 4 => ['Grazie per le quattro stelle. Apprezziamo il tuo feedback.'],
            str_starts_with($language, 'pt') && $rating >= 5 => ['Obrigado pelas cinco estrelas. Agradecemos o seu apoio.', 'Agradecemos muito a avaliação de cinco estrelas.'],
            str_starts_with($language, 'pt') && $rating === 4 => ['Obrigado pelas quatro estrelas. Agradecemos o seu feedback.'],
            preg_match('/^(?:es|fr|de|it|pt)/', $language) === 1 => [$this->ratingOnlyFallback($rating, substr($language, 0, 2))],
            $rating >= 5 => [
                'Thanks for the five stars. We appreciate your support.',
                "We're grateful for the five-star rating.",
                'Thank you for the five-star rating—we truly appreciate it.',
                'Many thanks for the five stars!',
                'Five stars—thank you so much!',
                'We really appreciate the five-star rating. Thank you!',
            ],
            $rating === 4 => [
                'Thanks for the four stars. We appreciate it.',
                "We're grateful for the four-star rating.",
                'Thank you for rating us four stars.',
                'Many thanks for the four-star rating!',
                'Four stars—thank you! We appreciate it.',
                'Thanks so much for the four stars.',
            ],
            $rating === 3 => [
                "Thank you for the rating. We'd appreciate any additional details.",
                "Thanks for the three stars. If you're open to sharing more, we'd be glad to listen.",
                'We appreciate your rating. Any added context would help us learn more.',
                'Thank you for the three-star rating. We would welcome more detail.',
                'Thanks for taking the time to rate us. We would love to learn more.',
                'We appreciate the three stars. If you\'d like to share more, we\'re listening.',
            ],
            default => [
                "Thank you for the rating. If you're open to sharing more, we'd appreciate the chance to understand what happened.",
                "Thanks for your rating. We'd welcome any additional details that could help us understand what happened.",
                "Thank you for taking a moment to rate us. If you're willing to share more, it would help us learn what went wrong.",
                "We appreciate the rating. If you'd like to add more context, we'd be glad to understand it better.",
                'Thank you for leaving a rating. We would value the chance to learn more.',
                'We appreciate that you took the time to rate us. Any additional context would be helpful.',
            ],
        };
        $tenantKey = $this->tenantRunKey($input->tenantId);
        $locationKey = $this->locationRunKey($input->tenantId, $input->locationId);
        $poolKey = $locationKey.':'.$languageCode.':'.$ratingBucket;
        $usedVariants = $this->usedRatingOnlyVariantsByPool[$poolKey] ?? [];
        $locationBatchReplies = $this->generatedRepliesByLocation[$this->locationRunKey($input->tenantId, $input->locationId)] ?? [];
        $tenantBatchReplies = $this->generatedRepliesByTenant[$tenantKey] ?? [];

        $recentReplies = [...$input->recentReplyHistory, ...$locationBatchReplies, ...$tenantBatchReplies];
        $start = abs(crc32($poolKey.':'.$input->reviewId)) % count($variants);
        for ($offset = 0; $offset < count($variants); $offset++) {
            $variant = $variants[($start + $offset) % count($variants)];
            $normalizedVariant = $this->normalizedDuplicateText($variant);

            if (in_array($normalizedVariant, $usedVariants, true)) {
                continue;
            }

            if (collect($recentReplies)->contains(fn (string $recent): bool => $this->textsAreNearDuplicates($variant, $recent))) {
                continue;
            }

            $this->usedRatingOnlyVariantsByPool[$poolKey][] = $normalizedVariant;

            return $variant;
        }

        for ($offset = 0; $offset < count($variants); $offset++) {
            $variant = $variants[($start + $offset) % count($variants)];
            $normalizedVariant = $this->normalizedDuplicateText($variant);

            if (! in_array($normalizedVariant, $usedVariants, true)) {
                $this->usedRatingOnlyVariantsByPool[$poolKey][] = $normalizedVariant;

                return $variant;
            }
        }

        return $variants[$start];
    }

    private function textsAreNearDuplicates(string $first, string $second): bool
    {
        $normalizedFirst = $this->normalizedDuplicateText($first);
        $normalizedSecond = $this->normalizedDuplicateText($second);

        if ($normalizedFirst === '' || $normalizedSecond === '') {
            return false;
        }

        similar_text($normalizedFirst, $normalizedSecond, $percent);

        return $percent >= 92.0;
    }

    /**
     * @return array<int, string>
     */
    private function basicPreserveTerms(Review $review): array
    {
        return $this->uniqueReplyTerms(array_values(array_filter([
            $review->location?->name,
            $review->location?->city,
            $review->location?->state,
            $review->location?->country,
        ], fn (?string $value): bool => filled($value))));
    }

    /**
     * @return array<string, mixed>
     */
    private function manualReplyStyleHints(Review $review, ?string $language): array
    {
        $recentManualReplies = ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->when(filled($language), fn ($query) => $query->where('language', $language))
            ->whereHas('events', fn ($query) => $query->where('event_type', ReviewReplyDraftEventType::DRAFT_EDITED))
            ->latest('id')
            ->limit(5)
            ->pluck('draft_text')
            ->filter(fn (?string $draftText): bool => filled($draftText));

        if ($recentManualReplies->isEmpty()) {
            return [
                'preferred_length' => 'short',
                'example_openings' => [],
                'sign_off_style' => null,
            ];
        }

        $averageWords = (int) round($recentManualReplies
            ->map(fn (string $draftText): int => str_word_count(Str::ascii($draftText)))
            ->avg() ?? 0);
        $openings = $recentManualReplies
            ->map(fn (string $draftText): string => trim((string) Str::before($draftText, '.')))
            ->filter()
            ->take(2)
            ->values()
            ->all();

        return [
            'preferred_length' => $averageWords <= 20 ? 'short' : ($averageWords <= 40 ? 'medium' : 'long'),
            'example_openings' => $openings,
            'sign_off_style' => null,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function recentSuggestedRepliesForAntiRepetition(Review $review): array
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->where('review_id', '!=', $review->id)
            ->latest('id')
            ->limit(8)
            ->pluck('draft_text')
            ->filter(fn (?string $draftText): bool => filled($draftText))
            ->map(fn (string $draftText): string => Str::limit(Str::squish($draftText), 180, ''))
            ->values()
            ->all();
    }

    private function reviewHasOwnerAnswer(Review $review): bool
    {
        return $review->has_owner_answer
            || $review->is_answered
            || filled($review->owner_answer)
            || filled($review->owner_reply_text);
    }

    /**
     * @param  array<string, mixed>  $generationMetadata
     * @return array<string, mixed>
     */
    private function metadata(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, ?ReviewRiskAlert $riskAlert, ReviewReplyGenerationResult $generationResult, array $generationMetadata, AiReplyResolvedSettings $aiReplySettings, array $options = []): array
    {
        return [
            'source' => $generationResult->provider,
            'provider' => $generationResult->provider,
            'model' => $generationResult->model,
            'prompt_version' => $generationResult->promptVersion,
            'ai_attempted' => $generationMetadata['ai_attempted'],
            'provider_attempted' => $generationMetadata['provider_attempted'],
            'provider_succeeded' => $generationMetadata['provider_succeeded'],
            'ai_failed' => $generationMetadata['ai_failed'],
            'fallback_used' => $generationMetadata['fallback_used'],
            'generation_source' => $generationMetadata['generation_source'],
            'v2_enabled' => $generationMetadata['v2_enabled'] ?? true,
            'v2_strategy' => $generationMetadata['v2_strategy'] ?? null,
            'v2_fallback_used' => $generationMetadata['v2_fallback_used'] ?? false,
            'v2_generation_path' => $generationMetadata['v2_generation_path'] ?? null,
            'import_source' => $options['import_source'] ?? null,
            'generator' => $options['generator'] ?? 'central_ai_reply_service',
            'google_api_calls' => (int) ($options['google_api_calls'] ?? 0),
            'failure_reason' => $generationMetadata['failure_reason'],
            'fallback_reason' => $generationMetadata['fallback_reason'],
            'local_variant_used' => $generationMetadata['local_variant_used'],
            'provider_rejected_reason' => $generationMetadata['provider_rejected_reason'],
            'first_provider_rejected_reason' => $generationMetadata['first_provider_rejected_reason'] ?? null,
            'final_selection_reason' => $generationMetadata['final_selection_reason'],
            'provider_error_type' => $generationMetadata['provider_error_type'],
            'validation_failed_reason' => $generationMetadata['validation_failed_reason'],
            'generation_attempt_count' => $generationMetadata['generation_attempt_count'],
            'openai_status' => $generationMetadata['openai_status'],
            'openai_error_code' => $generationMetadata['openai_error_code'],
            'openai_error_type' => $generationMetadata['openai_error_type'],
            'openai_safe_message' => $generationMetadata['openai_safe_message'],
            'openai_response_shape' => $generationMetadata['openai_response_shape'],
            'openai_retry_after' => $generationMetadata['openai_retry_after'],
            'openai_retryable' => $generationMetadata['openai_retryable'],
            'openai_message_classification' => $generationMetadata['openai_message_classification'],
            'openai_attempts' => $generationMetadata['openai_attempts'],
            'provider_exception_class' => $generationMetadata['provider_exception_class'] ?? null,
            'provider_exception_message' => $generationMetadata['provider_exception_message'] ?? null,
            'provider_exception_stage' => $generationMetadata['provider_exception_stage'] ?? null,
            'unsupported_terms' => $generationMetadata['unsupported_terms'],
            'seo_terms_used' => $generationMetadata['seo_terms_used'],
            'soft_unsupported_terms' => $generationMetadata['soft_unsupported_terms'],
            'grounding_warnings' => $generationMetadata['grounding_warnings'],
            'quality_retry_used' => $generationMetadata['quality_retry_used'],
            'quality_evaluation' => $generationMetadata['quality_evaluation'],
            'language_quality_retry_used' => $generationMetadata['language_quality_retry_used'],
            'quality_retry_attempted' => $generationMetadata['quality_retry_attempted'],
            'quality_retry_succeeded' => $generationMetadata['quality_retry_succeeded'],
            'language_quality_obvious_broken_grammar' => $generationMetadata['language_quality_obvious_broken_grammar'],
            'language_quality_mixed_language' => $generationMetadata['language_quality_mixed_language'],
            'language_quality_corrupted_diacritics' => $generationMetadata['language_quality_corrupted_diacritics'],
            'language_quality_placeholder' => $generationMetadata['language_quality_placeholder'],
            'forbidden_phrase_detected' => $generationMetadata['forbidden_phrase_detected'],
            'reply_language' => $generationMetadata['reply_language'],
            'reply_language_source' => $generationMetadata['reply_language_source'],
            'language_metadata_conflict' => $generationMetadata['language_metadata_conflict'],
            'expected_reply_language' => $generationMetadata['expected_reply_language'],
            'detected_reply_language' => $generationMetadata['detected_reply_language'],
            'language_source' => $generationMetadata['language_source'],
            'provider_original_language_without_original_text' => $generationMetadata['provider_original_language_without_original_text'],
            'text_used_for_reply' => $generationMetadata['text_used_for_reply'],
            'requires_human_escalation' => $generationMetadata['requires_human_escalation'],
            'escalation_reason' => $generationMetadata['escalation_reason'],
            'brand_voice_applied' => $generationMetadata['brand_voice_applied'],
            'recent_reply_history_count' => $generationMetadata['recent_reply_history_count'],
            'review_aspects_present' => $generationMetadata['review_aspects_present'],
            'review_aspects_available_labels' => $generationMetadata['review_aspects_available_labels'],
            'review_aspects_used' => $generationMetadata['review_aspects_used'],
            'review_aspects_used_labels' => $generationMetadata['review_aspects_used_labels'],
            'prompt_included_review_aspects' => $generationMetadata['prompt_included_review_aspects'],
            'review_text_positive_highlights' => $generationMetadata['review_text_positive_highlights'] ?? [],
            'review_text_improvement_highlights' => $generationMetadata['review_text_improvement_highlights'] ?? [],
            'prompt_included_review_text_highlights' => $generationMetadata['prompt_included_review_text_highlights'] ?? false,
            'review_text_highlights_used' => $generationMetadata['review_text_highlights_used'] ?? false,
            'suggested_reply_hidden_for_published' => $this->reviewHasOwnerAnswer($review),
            'romanian_missing_auxiliary' => $generationMetadata['romanian_missing_auxiliary'],
            'romanian_broken_ne_hyphen' => $generationMetadata['romanian_broken_ne_hyphen'],
            'ai_reply_setting_source' => $aiReplySettings->source,
            'seo_mode' => $aiReplySettings->seoMode,
            'approval_mode' => $aiReplySettings->approvalMode,
            'ai_reply_settings' => $generationMetadata['ai_reply_settings'],
            'generator_context' => $this->generatorContext($brandVoice, $aiReplySettings),
            'safety_flags' => $generationResult->safetyFlags,
            'generator_metadata' => $generationResult->metadata,
            'brand_voice_tone' => $brandVoice?->tone,
            'brand_voice_summary' => $brandVoice?->summary(),
            'review_analysis_result_id' => $analysisResult?->id,
            'review_risk_alert_id' => $riskAlert?->id,
            'analysis_version' => $analysisResult?->analysis_version,
            'risk_level' => $analysisResult?->risk_level,
            'sentiment' => $analysisResult?->sentiment,
            'recommended_action' => $analysisResult?->recommended_action,
            'rating' => $review->rating,
            'safety_rules' => [
                'never include private customer, patient, or client details',
                'never promise refunds',
                'never say "we guarantee"',
                'never admit legal liability',
                'never mention internal risk scores',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function generatorContext(?BrandVoiceSetting $brandVoice, AiReplyResolvedSettings $aiReplySettings): array
    {
        return [
            'brand_voice' => $this->safeText($brandVoice?->summary()),
            'brand_voice_tone' => $this->safeText($brandVoice?->tone),
            'setting_tone' => $this->safeText($aiReplySettings->tone),
            'forbidden_phrases' => $this->safeStringList(array_merge(
                $brandVoice?->forbidden_phrases ?? [],
                $aiReplySettings->forbiddenPhrases,
            )),
            'approved_phrases' => $this->safeStringList(array_merge(
                $brandVoice?->approved_phrases ?? [],
                $aiReplySettings->approvedPhrases,
            )),
            'seo_mode' => $aiReplySettings->seoMode,
            'approval_mode' => $aiReplySettings->approvalMode,
        ];
    }

    private function createOrUpdateTask(ReviewReplyDraft $draft, ?ReviewAnalysisResult $analysisResult): ReputationTask
    {
        $sourceKey = 'review-reply-draft:'.$draft->review_id;
        $metadata = [
            'review_id' => $draft->review_id,
            'review_reply_draft_id' => $draft->id,
            'review_analysis_result_id' => $analysisResult?->id,
            'risk_level' => $draft->risk_level,
            'priority' => in_array($draft->risk_level, ['high', 'critical'], true) ? 'high' : 'normal',
        ];

        $task = ReputationTask::query()
            ->where('tenant_id', $draft->tenant_id)
            ->where('location_id', $draft->location_id)
            ->where('source_key', $sourceKey)
            ->first();

        $attributes = [
            'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
            'title' => in_array($draft->risk_level, ['high', 'critical'], true)
                ? 'Review and approve high-risk reply draft'
                : 'Review reply draft',
            'description' => 'Review and approve the generated reply draft before publishing manually.',
            'source' => 'review_reply_draft',
            'metadata' => $metadata,
        ];

        if ($task === null) {
            return ReputationTask::query()->create(array_merge([
                'tenant_id' => $draft->tenant_id,
                'location_id' => $draft->location_id,
                'status' => ReputationTaskStatus::OPEN,
                'source_key' => $sourceKey,
            ], $attributes));
        }

        if (! in_array($task->status, [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED], true)) {
            $task->update($attributes);
        }

        return $task->refresh();
    }

    private function ensureAnalysisResultMatchesReview(ReviewAnalysisResult $analysisResult): void
    {
        if (
            $analysisResult->review === null
            || $analysisResult->tenant === null
            || $analysisResult->location === null
            || $analysisResult->review->tenant_id !== $analysisResult->tenant_id
            || $analysisResult->review->location_id !== $analysisResult->location_id
            || $analysisResult->location->tenant_id !== $analysisResult->tenant_id
        ) {
            throw new InvalidArgumentException('Review analysis result tenant/location relationship is inconsistent.');
        }
    }
}
