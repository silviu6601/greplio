<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Jobs\Greplio\GenerateReviewReplyDraftJob;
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
use App\Services\Greplio\ReviewReplies\ReviewReplyIntelligenceGenerator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class ReviewReplyDraftService
{
    /**
     * @var array<string, array<int, string>>
    /** @var array<string, array<int, string>> */
    private array $usedRatingOnlyVariantsByPool = [];

    /**
     * @var array<string, array<int, string>>
     */
    private array $usedAiRatingOnlyRepliesByPool = [];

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
     * Step 25C — queue preparation/generation of a suggested reply.
     *
     * AI generation never runs while a dashboard page, table or slide-over is
     * rendered. This is the single entry point the Reviews UI (and any other
     * request-time caller) uses; the queued job runs createDraftForReview with
     * the configured engine. Eligibility is unchanged: without force an
     * already-answered review and an existing (possibly human-edited or
     * approved) draft are left untouched.
     *
     * @param  array<string, mixed>  $options
     */
    public function queueDraftForReview(Review $review, string $trigger = 'manual_generate', bool $force = false, array $options = []): bool
    {
        $review->loadMissing(['latestAnalysisResult', 'tenant']);

        if (! $force && ($this->reviewHasOwnerAnswer($review) || $this->existingDraftForReview($review) !== null)) {
            return false;
        }

        GenerateReviewReplyDraftJob::dispatch($review->id, $force, $trigger);

        return true;
    }

    /**
     * Step 25C — queue a regeneration of an existing suggested reply.
     *
     * Authorisation and the published-draft guard are the same ones the
     * synchronous regeneration used, and the previous text is preserved in the
     * regeneration event so a human edit is never lost silently.
     *
     * @throws AuthorizationException
     */
    public function queueRegeneration(ReviewReplyDraft $draft, User $user, Tenant $tenant, string $trigger = 'manual_regenerate'): bool
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);
        $draft = $draft->fresh() ?? $draft;

        if ($draft->publish_status === ReviewReplyPublishStatus::PUBLISHED) {
            throw new InvalidArgumentException('Published drafts cannot be regenerated.');
        }

        GenerateReviewReplyDraftJob::dispatch($draft->review_id, true, $trigger);

        return true;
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
            'generation_trigger' => 'dataforseo_import',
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
            'fallback_used' => (bool) $generationMetadata['fallback_used'],
            'ai_attempted' => (bool) $generationMetadata['ai_attempted'],
            'provider_attempted' => (bool) $generationMetadata['provider_attempted'],
            'provider_succeeded' => (bool) $generationMetadata['provider_succeeded'],
            'failure_reason' => $generationMetadata['failure_reason'],
            'fallback_reason' => $generationMetadata['fallback_reason'],
            'provider_error_type' => $generationMetadata['provider_error_type'],
            'validation_failed_reason' => $generationMetadata['validation_failed_reason'],
            'generation_attempt_count' => $generationMetadata['generation_attempt_count'],
            'ai_generation_attempt_count' => $generationMetadata['ai_generation_attempt_count'] ?? 0,
            'ai_generation_repair_attempt_count' => $generationMetadata['ai_generation_repair_attempt_count'] ?? 0,
            'accepted_attempt_number' => $generationMetadata['accepted_attempt_number'] ?? 0,
            'rejected_attempt_count' => $generationMetadata['rejected_attempt_count'] ?? 0,
            'rejected_attempt_reasons' => $generationMetadata['rejected_attempt_reasons'] ?? [],
            'final_failure_category' => $generationMetadata['final_failure_category'] ?? null,
            'provider_call_succeeded' => $generationMetadata['provider_call_succeeded'] ?? false,
            'provider_output_accepted' => $generationMetadata['provider_output_accepted'] ?? false,
            'attempted_provider_name' => $generationMetadata['attempted_provider_name'] ?? null,
            'attempted_model' => $generationMetadata['attempted_model'] ?? null,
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
            'review_aspects_available_values' => $generationMetadata['review_aspects_available_values'] ?? [],
            'review_aspects_used' => $generationMetadata['review_aspects_used'],
            'review_aspects_used_labels' => $generationMetadata['review_aspects_used_labels'],
            'prompt_included_review_aspects' => $generationMetadata['prompt_included_review_aspects'],
            'safe_review_aspects_present' => $generationMetadata['safe_review_aspects_present'] ?? false,
            'weak_metadata_aspects_present' => $generationMetadata['weak_metadata_aspects_present'] ?? false,
            'prompt_included_safe_review_aspects' => $generationMetadata['prompt_included_safe_review_aspects'] ?? false,
            'prompt_included_weak_metadata_context' => $generationMetadata['prompt_included_weak_metadata_context'] ?? false,
        ];
    }

    /**
     * Full prompt trace for debugging. Returns everything previewDraftForReview
     * returns, plus the system prompt, user prompt, and raw generation input.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function debugPromptForReview(Review $review, array $options = []): array
    {
        $review->loadMissing(['latestAnalysisResult', 'tenant', 'location']);
        $analysisResult = $review->latestAnalysisResult;

        if ($analysisResult !== null) {
            $analysisResult->loadMissing(['review', 'tenant', 'location']);
        }

        $brandVoice = $this->brandVoiceSetting($review, $options);
        $aiReplySettings = $this->aiReplySettingsResolver->resolveForReview($review);
        $strategy = $this->replyStrategy($review, $analysisResult);
        $requiresApproval = $this->requiresApproval($review, $analysisResult, $aiReplySettings);

        // Build the generation input — same as normal generation
        $input = $this->generationInput($review, $analysisResult, $brandVoice, $strategy, $requiresApproval, $aiReplySettings);

        // Build prompts for debugging
        $systemPrompt = '';
        $userPrompt = '';
        $gen = $this->reviewReplyGeneratorResolver->resolve(
            providerOverride: 'openai',
            forceAi: true,
            modelOverride: $input->aiReplyModel,
        );
        try {
            $systemPrompt = $gen->buildDebugSystemPrompt($input);
        } catch (Throwable $e) {
            $systemPrompt = '(build error: '.$e->getMessage().')';
        }
        try {
            $userPrompt = $gen->buildDebugUserPrompt($input);
        } catch (Throwable $e) {
            $userPrompt = '(build error: '.$e->getMessage().')';
        }

        // Get the normal preview (runs actual generation)
        $preview = $this->previewDraftForReview($review, $options);

        return array_merge($preview, [
            'debug_system_prompt' => $systemPrompt,
            'debug_user_prompt' => $userPrompt,
            'debug_input' => [
                'review_id' => $review->id,
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'rating' => $review->rating,
                'original_review_text' => $review->original_review_text,
                'review_text' => $review->review_text,
                'text_used_for_reply' => $input->textUsedForReply,
                'text_used_for_reply_source' => $input->hasWrittenReview
                    ? (filled($review->original_review_text) ? 'original_review_text' : 'review_text')
                    : 'rating_only',
                'is_rating_only' => ! $input->hasWrittenReview,
                'language' => $input->language,
                'language_source' => $input->replyLanguageSource,
                'language_conflict_detected' => $input->languageMetadataConflict,
                'has_owner_answer' => $input->hasOwnerAnswer,
                'brand_voice_tone' => $brandVoice?->tone,
                'brand_voice_tone_present' => filled($brandVoice?->tone),
                'brand_voice_approved_phrases_count' => count($brandVoice?->approved_phrases ?? []),
                'brand_voice_approved_phrases_present' => ($brandVoice?->approved_phrases ?? []) !== [],
                'brand_voice_approved_phrases' => $brandVoice?->approved_phrases ?? [],
                'brand_voice_forbidden_phrases_count' => count($brandVoice?->forbidden_phrases ?? []),
                'brand_voice_forbidden_phrases_present' => ($brandVoice?->forbidden_phrases ?? []) !== [],
                'brand_voice_forbidden_phrases' => $brandVoice?->forbidden_phrases ?? [],
                'brand_voice_compliance_notes_present' => filled($brandVoice?->compliance_notes),
                'brand_voice_compliance_notes' => $brandVoice?->compliance_notes,
                'brand_voice_default_apology_style_present' => filled($brandVoice?->default_apology_style),
                'brand_voice_default_apology_style' => $brandVoice?->default_apology_style,
                'ai_enabled_resolved' => $aiReplySettings->enabled,
                'ai_enabled_source' => $aiReplySettings->source,
                'ai_disabled_reason' => $preview['fallback_reason'] ?? null,
                'provider' => $aiReplySettings->provider,
                'model' => $aiReplySettings->model,
                'reasoning_effort' => $aiReplySettings->reasoningEffort,
                'max_output_tokens' => $aiReplySettings->maxOutputTokens,
                'force_used' => (bool) ($options['force'] ?? false),
                'generation_trigger' => $options['generation_trigger'] ?? 'manual_debug',
                'review_aspects_raw' => $input->reviewAspects,
                'review_aspects_safe' => array_values(array_filter($input->reviewAspects, fn ($a) => in_array($a['label'] ?? '', ['Food', 'Service', 'Atmosphere'], true))),
                'review_aspects_weak' => array_values(array_filter($input->reviewAspects, fn ($a) => ! in_array($a['label'] ?? '', ['Food', 'Service', 'Atmosphere'], true))),
                'review_aspects_in_prompt' => $input->reviewAspects !== [],
                'review_highlights_trusted' => $input->reviewHighlights,
                'review_text_positive_highlights' => $input->reviewTextHighlights['positive'] ?? [],
                'review_text_improvement_highlights' => $input->reviewTextHighlights['improvement'] ?? [],
                'recent_suggested_replies_count' => count($input->styleHints['recent_suggested_replies'] ?? []),
                'recent_suggested_replies' => $input->styleHints['recent_suggested_replies'] ?? [],
                'manual_style_example_openings_count' => count($input->styleHints['example_openings'] ?? []),
                'manual_style_example_openings' => $input->styleHints['example_openings'] ?? [],
                'strategy' => $strategy,
                'risk_level' => $input->riskLevel,
                'requires_approval' => $requiresApproval,
                'requires_human_escalation' => $input->requiresHumanEscalation,
            ],
        ]);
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
                'original_language_reply_text' => $generation['validated_original_language_reply_text'] ?? $generationResult->metadata['original_language_reply_text'] ?? null,
                'review_language_code' => $generationResult->metadata['review_language_code'] ?? null,
                'generator_slug' => $generationResult->provider,
                'source' => $generationResult->provider,
                'tone' => $brandVoice?->tone,
                'language' => $generation['metadata']['reply_language'] ?? $analysisResult?->detected_language ?? $review->original_language,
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
    /**
     * Generate a single AI reply, evaluate it, and optionally repair once if safety allows.
     */
    private function generateSimple(
        Review $review,
        ReviewReplyGenerationInput $input,
        ReviewReplyGeneratorInterface $provider,
        ?BrandVoiceSetting $brandVoice,
        AiReplyResolvedSettings $aiReplySettings,
        string &$draftText,
        ReviewReplyGenerationResult &$result,
        bool &$providerSucceeded,
        ?string &$fallbackReason,
        string &$finalSelectionReason,
        bool &$providerCallSucceeded,
        bool &$providerOutputAccepted,
        int &$aiGenerationAttemptCount,
        int &$aiGenerationRepairAttemptCount,
        int &$acceptedAttemptNumber,
        int &$rejectedAttemptCount,
        array &$rejectedAttemptReasons,
        ?string &$finalFailureCategory,
        bool &$evaluatorPassed,
        ?int &$evaluatorScore,
        array &$evaluatorHardFailures,
        array &$evaluatorWarnings,
        bool &$qualityRetryAttempted,
        bool &$qualityRetrySucceeded,
        ?string &$firstProviderRejectedReason,
        ?string &$rejectedProviderReply,
        bool &$languageQualityNormalized,
        array &$languageQualityCorrections,
        array &$failureDiagnostics,
    ): void {
        // --- ATTEMPT 1: Generate ---
        try {
            $genResult = $provider->generate($input);
            $providerCallSucceeded = true;
            $aiGenerationAttemptCount++;
        } catch (Throwable $exception) {
            $failureDiagnostics = $this->safeFailureDiagnostics($exception);
            $fallbackReason = $failureDiagnostics['failure_reason'] ?? 'openai_generation_failed';
            $finalSelectionReason = 'provider_exception';
            $finalFailureCategory = 'provider_error';
            $rejectedAttemptCount = 1;
            $rejectedAttemptReasons[] = "attempt_1: {$fallbackReason}";

            return;
        }

        // --- Sanitize + normalize ---
        $draftText = $this->sanitize($genResult->draftText, $brandVoice, $aiReplySettings);
        $normalization = $this->normalizeRomanianGrammar($draftText, $this->normalizationLanguage($genResult, $input));
        $draftText = $normalization['text'];
        $languageQualityNormalized = $normalization['corrections'] !== [];
        $languageQualityCorrections = $normalization['corrections'];

        // --- Minimal safety check ---
        $safetyFailure = $this->minimalSafetyFailure($draftText, $input);
        if ($safetyFailure !== null) {
            if ($this->isRepairableSafetyFailure($safetyFailure)) {
                $qualityRetryAttempted = true;
                $rejectedAttemptCount = 1;
                $rejectedAttemptReasons[] = "attempt_1: {$safetyFailure}";
                $firstProviderRejectedReason = $safetyFailure;
                $rejectedProviderReply = $draftText;
                $repairInstruction = $this->buildSafetyRepairInstruction($safetyFailure, $input);
                goto repair_block;
            }

            $fallbackReason = $safetyFailure;
            $finalSelectionReason = 'provider_rejected_after_safety';
            $finalFailureCategory = 'true_safety';
            $rejectedAttemptCount = 1;
            $rejectedAttemptReasons[] = "attempt_1: {$safetyFailure}";

            return;
        }

        // --- Run production safety evaluator ---
        $groundingDiagnostics = $this->groundingDiagnostics($draftText, $input);
        $qualityEvaluation = $this->qualityEvaluation($draftText, $review, $input, $groundingDiagnostics);

        // Check exact duplicates
        if ($qualityEvaluation->passed) {
            $exactDupBlocking = $this->findExactDuplicateActionableA($draftText, $review, $input);
            if ($exactDupBlocking !== null) {
                $qualityEvaluation = new ReviewReplyQualityEvaluation(
                    passed: false,
                    score: $qualityEvaluation->score - 5,
                    reasons: array_merge($qualityEvaluation->reasons, ['exact_duplicate_actionable']),
                    hardFailureReasons: array_merge($qualityEvaluation->hardFailureReasons, ['exact_duplicate_actionable']),
                    rewriteInstruction: $this->buildDuplicateRepairInstruction($draftText, $input, $exactDupBlocking),
                    languageDetected: $qualityEvaluation->languageDetected,
                    languageExpected: $qualityEvaluation->languageExpected,
                    groundedTermsUsed: $qualityEvaluation->groundedTermsUsed,
                    unsupportedTermsFound: $qualityEvaluation->unsupportedTermsFound,
                );
            }
        }

        // --- Accept if evaluator passed ---
        if ($qualityEvaluation->passed) {
            $result = $genResult;
            $providerSucceeded = true;
            $providerOutputAccepted = true;
            $acceptedAttemptNumber = 1;
            $evaluatorPassed = true;
            $evaluatorScore = $qualityEvaluation->score;
            $evaluatorHardFailures = [];
            $evaluatorWarnings = $qualityEvaluation->warnings();
            $finalFailureCategory = null;
            $finalSelectionReason = 'provider_generated';

            return;
        }

        // --- Truly unrepairable hard safety failures: do not retry ---
        $unrepairableHardFailures = array_intersect($qualityEvaluation->hardFailureReasons, [
            'contains_needs_approval', 'asks_for_review_change',
            'unsafe_promotional_claim', 'unexpected_script_characters',
        ]);
        if ($unrepairableHardFailures !== []) {
            $fallbackReason = implode(', ', $unrepairableHardFailures);
            $finalSelectionReason = 'provider_rejected_after_safety';
            $finalFailureCategory = 'true_safety';
            $rejectedAttemptCount = 1;
            $rejectedAttemptReasons[] = 'attempt_1: '.implode(', ', $qualityEvaluation->hardFailureReasons);
            $evaluatorPassed = false;
            $evaluatorScore = $qualityEvaluation->score;
            $evaluatorHardFailures = $qualityEvaluation->hardFailures();
            $evaluatorWarnings = $qualityEvaluation->warnings();
            $firstProviderRejectedReason = $qualityEvaluation->reasons[0] ?? 'validation_rejected';
            $rejectedProviderReply = $draftText;

            return;
        }

        // --- Repairable hard safety: offers_compensation → repair ---
        if (in_array('offers_compensation', $qualityEvaluation->hardFailureReasons, true)) {
            $qualityRetryAttempted = true;
            $rejectedAttemptCount = 1;
            $rejectedAttemptReasons[] = 'attempt_1: offers_compensation';
            $firstProviderRejectedReason = 'offers_compensation';
            $rejectedProviderReply = $draftText;
            $repairInstruction = $this->buildSafetyRepairInstruction('offers_compensation', $input);
            goto repair_block;
        }

        // --- Repairable: attempt one safety correction ---
        // --- Quality warnings only: no hard safety failures → accept as-is ---
        if ($qualityEvaluation->hardFailureReasons === []) {
            $result = $genResult;
            $providerSucceeded = true;
            $providerOutputAccepted = true;
            $acceptedAttemptNumber = 1;
            $evaluatorPassed = true;
            $evaluatorScore = $qualityEvaluation->score;
            $evaluatorHardFailures = [];
            $evaluatorWarnings = $qualityEvaluation->warnings();
            $finalFailureCategory = null;
            $finalSelectionReason = 'provider_generated_quality_warnings';

            return;
        }

        // --- Quality + real hard failures: attempt one safety correction ---
        $qualityRetryAttempted = true;
        $rejectedAttemptCount = 1;
        $rejectedAttemptReasons[] = 'attempt_1: '.implode(', ', $qualityEvaluation->hardFailureReasons);
        $firstProviderRejectedReason = $qualityEvaluation->hardFailureReasons[0] ?? 'validation_rejected';
        $rejectedProviderReply = $draftText;

        $repairInstruction = $qualityEvaluation->rewriteInstruction
            ?? 'Rewrite this reply. Make it more specific, natural, and human-sounding. Address any safety issues.';

        repair_block:

        // --- ATTEMPT 2: Repair ---
        try {
            $repairInput = $input->withRewriteInstruction($repairInstruction, 2);
            $repairResult = $provider->generate($repairInput);
            $aiGenerationRepairAttemptCount++;
            $aiGenerationAttemptCount++;
        } catch (Throwable $exception) {
            $failureDiagnostics = $this->safeFailureDiagnostics($exception);
            $fallbackReason = $failureDiagnostics['failure_reason'] ?? 'openai_repair_failed';
            $finalSelectionReason = 'repair_provider_exception';
            $finalFailureCategory = 'provider_error';
            $evaluatorPassed = false;

            return;
        }

        // --- Sanitize repair ---
        $draftText = $this->sanitize($repairResult->draftText, $brandVoice, $aiReplySettings);
        $normalization = $this->normalizeRomanianGrammar($draftText, $input->language);
        $draftText = $normalization['text'];
        $languageQualityNormalized = $languageQualityNormalized || $normalization['corrections'] !== [];
        $languageQualityCorrections = array_merge($languageQualityCorrections, $normalization['corrections']);

        // --- Evaluate repair ---
        $repairSafety = $this->minimalSafetyFailure($draftText, $input);
        if ($repairSafety !== null) {
            if (! $this->isRepairableSafetyFailure($repairSafety)) {
                $fallbackReason = $repairSafety;
                $finalSelectionReason = 'repair_rejected_after_safety';
                $finalFailureCategory = 'true_safety';
                $evaluatorPassed = false;

                return;
            }
            // Repairable safety failure on repair: add to reasons and continue evaluation
            $rejectedAttemptReasons[] = "repair_safety: {$repairSafety}";
        }

        $repairGrounding = $this->groundingDiagnostics($draftText, $input);
        $repairEvaluation = $this->qualityEvaluation($draftText, $review, $input, $repairGrounding);

        if ($repairEvaluation->passed) {
            $exactDupBlocking = $this->findExactDuplicateActionableA($draftText, $review, $input);
            if ($exactDupBlocking !== null) {
                // Run one focused duplicate repair before giving up
                $dupRepairInstruction = $this->buildDuplicateRepairInstruction($draftText, $input, $exactDupBlocking);
                $rejectedAttemptReasons[] = 'attempt_2: exact_duplicate_actionable';

                try {
                    $dupRepairInput = $input->withRewriteInstruction($dupRepairInstruction, 3);
                    $dupRepairResult = $provider->generate($dupRepairInput);
                    $aiGenerationRepairAttemptCount++;
                    $aiGenerationAttemptCount++;
                } catch (Throwable $exception) {
                    $fallbackReason = 'duplicate_repair_failed';
                    $finalSelectionReason = 'duplicate_repair_exception';
                    $finalFailureCategory = 'provider_error';
                    $evaluatorPassed = false;

                    return;
                }

                $draftText = $this->sanitize($dupRepairResult->draftText, $brandVoice, $aiReplySettings);

                $dupSafety = $this->minimalSafetyFailure($draftText, $input);
                if ($dupSafety !== null && ! $this->isRepairableSafetyFailure($dupSafety)) {
                    $fallbackReason = $dupSafety;
                    $finalSelectionReason = 'duplicate_repair_rejected_after_safety';
                    $finalFailureCategory = 'true_safety';
                    $evaluatorPassed = false;

                    return;
                }

                $dupGrounding = $this->groundingDiagnostics($draftText, $input);
                $repairEvaluation = $this->qualityEvaluation($draftText, $review, $input, $dupGrounding);

                if ($repairEvaluation->passed) {
                    $dupBlocking = $this->findExactDuplicateActionableA($draftText, $review, $input);
                    if ($dupBlocking !== null) {
                        $repairEvaluation = new ReviewReplyQualityEvaluation(
                            passed: false,
                            score: $repairEvaluation->score - 5,
                            reasons: array_merge($repairEvaluation->reasons, ['exact_duplicate_actionable']),
                            hardFailureReasons: array_merge($repairEvaluation->hardFailureReasons, ['exact_duplicate_actionable']),
                            rewriteInstruction: null,
                            languageDetected: $repairEvaluation->languageDetected,
                            languageExpected: $repairEvaluation->languageExpected,
                            groundedTermsUsed: $repairEvaluation->groundedTermsUsed,
                            unsupportedTermsFound: $repairEvaluation->unsupportedTermsFound,
                        );
                    }
                }

                if ($repairEvaluation->passed) {
                    $result = $dupRepairResult;
                    $providerSucceeded = true;
                    $providerOutputAccepted = true;
                    $acceptedAttemptNumber = 3;
                    $evaluatorPassed = true;
                    $evaluatorScore = $repairEvaluation->score;
                    $evaluatorHardFailures = [];
                    $evaluatorWarnings = $repairEvaluation->warnings();
                    $qualityRetrySucceeded = true;
                    $finalFailureCategory = null;
                    $finalSelectionReason = 'duplicate_repair_accepted';

                    return;
                }

                // Duplicate repair also failed
                $rejectedAttemptReasons[] = 'attempt_3: '.implode(', ', $repairEvaluation->reasons);
            }
        }

        if ($repairEvaluation->passed) {
            $result = $repairResult;
            $providerSucceeded = true;
            $providerOutputAccepted = true;
            $acceptedAttemptNumber = 2;
            $evaluatorPassed = true;
            $evaluatorScore = $repairEvaluation->score;
            $evaluatorHardFailures = [];
            $evaluatorWarnings = $repairEvaluation->warnings();
            $qualityRetrySucceeded = true;
            $finalFailureCategory = null;
            $finalSelectionReason = 'repair_accepted';

            return;
        }

        // --- Quality warnings only: accept repair despite quality warnings ---
        if ($repairEvaluation->hardFailureReasons === []) {
            $result = $repairResult;
            $providerSucceeded = true;
            $providerOutputAccepted = true;
            $acceptedAttemptNumber = 2;
            $evaluatorPassed = true;
            $evaluatorScore = $repairEvaluation->score;
            $evaluatorHardFailures = [];
            $evaluatorWarnings = $repairEvaluation->warnings();
            $qualityRetrySucceeded = true;
            $finalFailureCategory = null;
            $finalSelectionReason = 'repair_accepted_quality_warnings';

            return;
        }

        // --- Repair also failed ---
        $fallbackReason = 'repair_rejected';
        $finalSelectionReason = 'repair_rejected';
        $finalFailureCategory = 'unresolved_quality';
        $evaluatorPassed = false;
        $evaluatorScore = $repairEvaluation->score;
        $evaluatorHardFailures = $repairEvaluation->hardFailures();
        $evaluatorWarnings = $repairEvaluation->warnings();
        $rejectedAttemptReasons[] = 'attempt_2: '.implode(', ', $repairEvaluation->reasons);
    }

    private function generateDraft(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, string $strategy, bool $requiresApproval, array $options, AiReplyResolvedSettings $aiReplySettings): array
    {
        $input = $this->generationInput($review, $analysisResult, $brandVoice, $strategy, $requiresApproval, $aiReplySettings);

        $draftText = '';
        $result = new ReviewReplyGenerationResult(
            draftText: '',
            provider: 'placeholder',
            model: null,
            promptVersion: 'simple-v1',
        );
        $preflightFailureReason = $this->aiPreflightFailureReason($input, $aiReplySettings, $options);
        $provider = $this->resolveGenerator($options, $aiReplySettings, $preflightFailureReason);
        $providerAttempted = $preflightFailureReason === null;
        $providerSucceeded = false;
        $fallbackReason = null;
        $finalSelectionReason = 'provider_generated';
        $failureDiagnostics = $this->safeFailureDiagnostics(null);
        $languageQualityNormalized = false;
        $languageQualityCorrections = [];
        $evaluatorPassed = false;
        $evaluatorScore = null;
        $evaluatorHardFailures = [];
        $evaluatorWarnings = [];
        $qualityRetryAttempted = false;
        $qualityRetrySucceeded = false;
        $firstProviderRejectedReason = null;
        $rejectedProviderReply = null;
        $aiGenerationAttemptCount = 0;
        $aiGenerationRepairAttemptCount = 0;
        $acceptedAttemptNumber = 0;
        $rejectedAttemptCount = 0;
        $rejectedAttemptReasons = [];
        $finalFailureCategory = null;
        $providerCallSucceeded = false;
        $providerOutputAccepted = false;
        $attemptedProviderName = null;
        $attemptedModel = null;

        if ($preflightFailureReason !== null) {
            $failureDiagnostics['failure_reason'] = $preflightFailureReason;
            $failureDiagnostics['openai_safe_message'] = match ($preflightFailureReason) {
                'missing_model' => 'OpenAI reply model is not configured for the resolved AI reply settings.',
                'openai_not_configured' => 'OpenAI reply provider is not configured for the resolved AI reply settings.',
                'provider_disabled_by_option' => 'AI provider calls were disabled by command option.',
                'provider_disabled' => 'AI reply generation is disabled.',
                default => null,
            };
            $fallbackReason = $preflightFailureReason;
            $finalSelectionReason = 'preflight_failure';
            $finalFailureCategory = 'provider_disabled';
            $draftText = $this->buildFallbackDraft($input);
            $result = new ReviewReplyGenerationResult(
                draftText: $draftText,
                provider: 'rule_based_v1',
                model: null,
                promptVersion: (string) ($input->aiPromptVersion ?: 'simple-v1'),
                safetyFlags: ['requires_manual_approval'],
                metadata: ['max_output_tokens' => null, 'attempts' => 1],
            );
        } else {
            $attemptedProviderName = $provider->providerSlug();
            $attemptedModel = $input->aiReplyModel;

            $this->generateSimple(
                $review, $input, $provider, $brandVoice, $aiReplySettings,
                $draftText, $result,
                $providerSucceeded, $fallbackReason, $finalSelectionReason,
                $providerCallSucceeded, $providerOutputAccepted,
                $aiGenerationAttemptCount, $aiGenerationRepairAttemptCount,
                $acceptedAttemptNumber, $rejectedAttemptCount, $rejectedAttemptReasons,
                $finalFailureCategory, $evaluatorPassed, $evaluatorScore,
                $evaluatorHardFailures, $evaluatorWarnings,
                $qualityRetryAttempted, $qualityRetrySucceeded,
                $firstProviderRejectedReason, $rejectedProviderReply,
                $languageQualityNormalized, $languageQualityCorrections,
                $failureDiagnostics,
            );

            if (! $providerSucceeded) {
                $draftText = $this->buildFallbackDraft($input);
                $result = new ReviewReplyGenerationResult(
                    draftText: $draftText,
                    provider: 'rule_based_v1',
                    model: null,
                    promptVersion: (string) ($input->aiPromptVersion ?: 'simple-v1'),
                    safetyFlags: ['requires_manual_approval'],
                    metadata: ['max_output_tokens' => null, 'attempts' => $aiGenerationAttemptCount],
                );
            }
        }

        $this->rememberGeneratedReply($review, $draftText);

        // Validate original-language reply if present
        $originalLanguageReplyText = $result->metadata['original_language_reply_text'] ?? null;

        // Normalize Romanian original-language reply text
        if ($providerSucceeded && filled($originalLanguageReplyText)) {
            $reviewLanguage = $input->originalLanguage
                ?? $this->reviewReplyLanguageResolver->resolve($review, $analysisResult)->replyLanguage;

            if ($reviewLanguage === 'ro') {
                $normalization = $this->normalizeRomanianGrammar($originalLanguageReplyText, 'ro');
                $originalLanguageReplyText = $normalization['text'];
            }
        }

        $originalLanguageReplyValidated = $originalLanguageReplyText;
        $originalLanguageReplyProviderSucceeded = $providerSucceeded && filled($originalLanguageReplyText);
        $originalLanguageReplyEvaluatorPassed = null;
        $originalLanguageReplyFallbackReason = null;

        if ($providerSucceeded && filled($originalLanguageReplyText)) {
            $reviewLanguage = $input->originalLanguage
                ?? $this->reviewReplyLanguageResolver->resolve($review, $analysisResult)->replyLanguage;

            if ($reviewLanguage !== 'en') {
                $safeFailure = $this->minimalSafetyFailure($originalLanguageReplyText, $input);
                if ($safeFailure !== null) {
                    $originalLanguageReplyEvaluatorPassed = false;
                    $originalLanguageReplyFallbackReason = $safeFailure;
                    $originalLanguageReplyValidated = null;
                } else {
                    // Original-language reply passed minimal safety checks.
                    // Full quality evaluation is skipped here; the evaluator's
                    // language_mismatch check would flag non-English replies.
                    $originalLanguageReplyEvaluatorPassed = true;
                }
            }
        }

        return [
            'draft_text' => $draftText,
            'result' => $result,
            'validated_original_language_reply_text' => $originalLanguageReplyValidated,
            'metadata' => [
                'ai_attempted' => $providerAttempted,
                'provider_attempted' => $providerAttempted,
                'provider_succeeded' => $providerSucceeded,
                'ai_failed' => false,
                'fallback_used' => ! $providerSucceeded,
                'generation_source' => $providerSucceeded ? 'ai' : 'fallback',
                'failure_reason' => null,
                'fallback_reason' => ! $providerSucceeded ? $fallbackReason : null,
                'local_variant_used' => false,
                'provider_rejected_reason' => $fallbackReason,
                'first_provider_rejected_reason' => $firstProviderRejectedReason,
                'rejected_provider_reply' => $rejectedProviderReply,
                'final_selection_reason' => $finalSelectionReason,
                'validation_failed_reason' => ! $providerSucceeded ? $fallbackReason : null,
                'provider_error_type' => $failureDiagnostics['openai_error_type'],
                'generation_attempt_count' => max(1, (int) ($result->metadata['attempts'] ?? 1)),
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
                'quality_retry_used' => $qualityRetryAttempted,
                'quality_evaluation' => [
                    'passed' => $evaluatorPassed,
                    'score' => $evaluatorScore,
                    'hard_failures' => $evaluatorHardFailures,
                    'warnings' => $evaluatorWarnings,
                ],
                'language_quality_retry_used' => $qualityRetryAttempted,
                'quality_retry_attempted' => $qualityRetryAttempted,
                'quality_retry_succeeded' => $qualityRetrySucceeded,
                'language_quality_obvious_broken_grammar' => false,
                'language_quality_mixed_language' => false,
                'language_quality_corrupted_diacritics' => false,
                'language_quality_placeholder' => false,
                'language_quality_normalized' => $languageQualityNormalized,
                'language_quality_corrections' => $languageQualityCorrections,
                'ai_generation_attempt_count' => $aiGenerationAttemptCount,
                'ai_generation_repair_attempt_count' => $aiGenerationRepairAttemptCount,
                'accepted_attempt_number' => $acceptedAttemptNumber,
                'rejected_attempt_count' => $rejectedAttemptCount,
                'rejected_attempt_reasons' => $rejectedAttemptReasons,
                'final_failure_category' => $finalFailureCategory,
                'provider_call_succeeded' => $providerCallSucceeded,
                'provider_output_accepted' => $providerOutputAccepted,
                'attempted_provider_name' => $attemptedProviderName,
                'attempted_model' => $attemptedModel,
                'evaluator_passed' => $evaluatorPassed,
                'evaluator_score' => $evaluatorScore,
                'evaluator_hard_failures' => $evaluatorHardFailures,
                'evaluator_warnings' => $evaluatorWarnings,
                'forbidden_phrase_detected' => collect($input->forbiddenPhrases)->contains(
                    fn (string $phrase): bool => $phrase !== '' && str_contains(Str::lower($draftText), Str::lower($phrase)),
                ),
                'reply_language' => $input->language,
                'reply_language_source' => $input->replyLanguageSource,
                'language_metadata_conflict' => $input->languageMetadataConflict,
                'expected_reply_language' => $input->language,
                'detected_reply_language' => $this->reviewReplyLanguageResolver->detectDominantLanguage($draftText),
                'language_source' => $input->replyLanguageSource,
                'provider_original_language_without_original_text' => $input->providerOriginalLanguageWithoutOriginalText,
                'text_used_for_reply' => $input->textUsedForReply,
                'requires_human_escalation' => $input->requiresHumanEscalation,
                'escalation_reason' => $input->escalationReason,
                'brand_voice_applied' => $brandVoice !== null,
                'recent_reply_history_count' => count($input->recentReplyHistory),
                'review_aspects_present' => $input->reviewAspects !== [],
                'review_aspects_available_labels' => array_column($input->reviewAspects, 'label'),
                'review_aspects_available_values' => array_map(
                    fn (array $aspect): array => ['label' => $aspect['label'], 'value' => $aspect['value']],
                    $input->reviewAspects,
                ),
                'review_aspects_used' => $this->reviewAspectLabelsUsed($draftText, $input->reviewAspects) !== [],
                'review_aspects_used_labels' => $this->reviewAspectLabelsUsed($draftText, $input->reviewAspects),
                'prompt_included_review_aspects' => $providerAttempted && $input->reviewAspects !== [] && ! $input->isLowInformationRatingOnly(),
                'safe_review_aspects_present' => $input->safeAspectLabels() !== [],
                'weak_metadata_aspects_present' => $input->weakMetadataAspectLabels() !== [],
                'prompt_included_safe_review_aspects' => $providerAttempted && $input->safeAspectLabels() !== [] && ! $input->isLowInformationRatingOnly(),
                'prompt_included_weak_metadata_context' => $providerAttempted && $input->weakMetadataAspectLabels() !== [] && ! $input->isRatingOnly,
                'review_text_positive_highlights' => $input->reviewTextHighlights['positive'] ?? [],
                'review_text_improvement_highlights' => $input->reviewTextHighlights['improvement'] ?? [],
                'prompt_included_review_text_highlights' => $providerAttempted && (($input->reviewTextHighlights['positive'] ?? []) !== [] || ($input->reviewTextHighlights['improvement'] ?? []) !== []),
                'review_text_highlights_used' => $this->reviewTextHighlightsUsed(
                    $draftText,
                    $input->reviewTextHighlights['positive'] ?? [],
                    $input->reviewTextHighlights['improvement'] ?? [],
                ),
                'generation_trigger' => $options['generation_trigger'] ?? null,
                'ai_enabled_resolved' => $aiReplySettings->enabled,
                'ai_disabled_reason' => ! $providerAttempted ? $preflightFailureReason : null,
                'ai_enabled_source' => match ($aiReplySettings->source) {
                    'config' => 'env',
                    'tenant' => 'tenant',
                    'location' => 'location',
                    default => 'default',
                },
                'force_used' => (bool) ($options['ai'] ?? false) && ! $aiReplySettings->enabled,
                'original_language_reply_provider_succeeded' => $originalLanguageReplyProviderSucceeded,
                'original_language_reply_evaluator_passed' => $originalLanguageReplyEvaluatorPassed,
                'original_language_reply_fallback_reason' => $originalLanguageReplyFallbackReason,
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

        // Low-information rating-only: a generic "free" (as in "feel free") is not compensation
        if ($input->isLowInformationRatingOnly() && preg_match('/\bfree\s+to\b/i', $draftText) === 1) {
            return null;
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

    /**
     * Safety failures that can be repaired by telling the AI what to avoid.
     */
    private function isRepairableSafetyFailure(string $failureReason): bool
    {
        return in_array($failureReason, [
            'openai_offers_compensation',
            'openai_rating_only_invented_details',
        ], true);
    }

    /**
     * Build a focused repair instruction that tells the AI exactly what went wrong.
     */
    private function buildSafetyRepairInstruction(string $failureReason, ReviewReplyGenerationInput $input): string
    {
        $instructions = ['You previously wrote a reply that was rejected for a safety issue. Rewrite from scratch.'];

        $reviewText = $input->textUsedForReply ?: ($input->reviewText ?: '');
        if ($reviewText !== '') {
            $excerpt = mb_strlen($reviewText) > 300
                ? mb_substr($reviewText, 0, 300).'…'
                : $reviewText;
            $instructions[] = "Original review text: {$excerpt}";
        }

        if (filled($input->language)) {
            $instructions[] = "Reply language: {$input->language}";
        }

        if ($input->rating !== null) {
            $instructions[] = "Rating: {$input->rating}/5";
        }

        $instructions[] = match ($failureReason) {
            'openai_offers_compensation', 'offers_compensation' => 'STRICTLY DO NOT offer compensation, refunds, discounts, waived fees, guarantees, or financial remedies. You may acknowledge the reviewer mentioned price, charge, or admission only as part of their complaint. Keep the reply factual, neutral, and grounded. Remove any offer.',
            'openai_rating_only_invented_details' => 'This is a RATING-ONLY review with no text. Do NOT mention any visit details, experiences, food items, drinks, service specifics, atmosphere details, or anything not in the review. Keep the reply short and general — a simple thank-you, appreciation, or concern note based only on the star rating.',
            default => 'Rewrite this reply to avoid the safety issue. Keep it factual, grounded in the review, and natural.',
        };

        $instructions[] = 'Return only the reply text.';

        return implode(' ', $instructions);
    }

    private function resolveGenerator(array $options, AiReplyResolvedSettings $aiReplySettings, ?string $preflightFailureReason): ReviewReplyGeneratorInterface
    {
        if ($preflightFailureReason !== null) {
            return $this->reviewReplyGeneratorResolver->fallback();
        }

        // Step 25C — when the configured production engine is the review-reply
        // intelligence engine, the provider/model come from GreplioAiRouter
        // configuration instead of the legacy OpenAI generator settings.
        if ($this->reviewReplyGeneratorResolver->intelligenceEnabled()) {
            return $this->reviewReplyGeneratorResolver->resolve(forceAi: true);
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

        if (! $aiReplySettings->globalEnabled) {
            return 'provider_disabled';
        }

        $explicitAi = ($options['provider'] ?? null) === 'openai' || (bool) ($options['ai'] ?? false);

        if (! $aiReplySettings->enabled && ! $explicitAi) {
            return 'provider_disabled';
        }

        if (! filled($aiReplySettings->model)) {
            return 'missing_model';
        }

        if ($this->reviewReplyGeneratorResolver->intelligenceEnabled()) {
            return $this->reviewReplyGeneratorResolver->engineConfigured()
                ? null
                : 'review_reply_intelligence_not_configured';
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
        // English is always the default suggested reply language.
        // Original-language reply is generated separately and stored in original_language_reply_text.
        $defaultReplyLanguage = 'en';
        $originalReviewLanguage = $language !== 'en' ? $language : null;

        $reviewUnderstanding = $this->reviewUnderstanding($review, $analysisResult, $detailSupport, $contextAnalysis, $defaultReplyLanguage, $reviewMode);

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
            language: $defaultReplyLanguage,
            hasWrittenReview: $hasWrittenReview,
            reviewMode: $reviewMode,
            requiresApproval: $requiresApproval,
            replyStrategy: $strategy,
            reviewerName: $this->cleanedReviewerName($review->reviewer_name),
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
     * Normalize known fixable Romanian grammar glitches from AI output.
     *
     * @return array{text: string, corrections: array<int, string>}
     */
    private function normalizeRomanianGrammar(string $draftText, ?string $language): array
    {
        if ($language !== 'ro' || $draftText === '') {
            return ['text' => $draftText, 'corrections' => []];
        }

        $corrections = [];
        $replacements = [
            'ne- acordat' => 'ne-ați acordat',
            'ne- oferit' => 'ne-ați oferit',
            'ne- ales' => 'ne-ați ales',
            'că găsit' => 'că ați găsit',
            'că apreciat' => 'că ați apreciat',
            'că ales' => 'că ați ales',
            'că oferit' => 'că ați oferit',
            'că acordat' => 'că ați acordat',
            /*
             * Step 25C — first-person forms of the same defect (the auxiliary
             * "ai" is dropped after "că"). Written replies by owners and by the
             * intelligence engine both produce this pattern in Romanian.
             */
            'că așteptat' => 'că ai așteptat',
            'că plecat' => 'că ai plecat',
            'că remarcat' => 'că ai remarcat',
            'că avut' => 'că ai avut',
            'că simțit' => 'că ai simțit',
        ];

        foreach ($replacements as $broken => $fixed) {
            if (str_contains($draftText, $broken)) {
                $draftText = str_replace($broken, $fixed, $draftText);
                $corrections[] = str_replace('"', '', json_encode($broken)).' → '.str_replace('"', '', json_encode($fixed));
            }
        }

        return ['text' => $draftText, 'corrections' => $corrections];
    }

    /**
     * Step 25C — the review-reply intelligence engine writes in the language of
     * the review, so its reply is grammar-normalised for that language instead
     * of for the default English suggestion.
     */
    private function normalizationLanguage(ReviewReplyGenerationResult $result, ReviewReplyGenerationInput $input): ?string
    {
        if ($result->provider !== ReviewReplyIntelligenceGenerator::PROVIDER_SLUG) {
            return $input->language;
        }

        return strtolower(trim((string) ($result->metadata['review_language_code'] ?? ''))) ?: ($input->originalLanguage ?: $input->language);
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
        return ($result->provider === 'openai' || $result->provider === 'openai_v2')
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

    /**
     * Filter out low-quality reviewer names before they reach the AI prompt.
     * Detects duplicated names (e.g. "stein stein"), blank, placeholder, or spammy names.
     */
    private function cleanedReviewerName(?string $name): ?string
    {
        $raw = $this->safeText($name);

        if ($raw === null || $raw === '') {
            return null;
        }

        // Reject explicit blank/placeholder names
        $placeholderPatterns = [
            '/^[-_.]+$/',
            '/^[0-9]+$/',
            '/^anonymous$/ui',
            '/^unknown$/ui',
            '/^guest$/ui',
        ];

        foreach ($placeholderPatterns as $pattern) {
            if (preg_match($pattern, $raw) === 1) {
                return null;
            }
        }

        // Detect duplicated first/last names like "stein stein"
        $parts = preg_split('/\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);

        if (count($parts) === 2) {
            $partLower = array_map(fn (string $s): string => Str::lower($s), $parts);
            if ($partLower[0] === $partLower[1]) {
                return null;
            }
        }

        // Title-case all-caps names (e.g., "ROMEO" → "Romeo")
        if (mb_strtoupper($raw) === $raw && preg_match('/^[A-Z\s]+$/u', $raw) === 1 && mb_strlen($raw) >= 2 && mb_strlen($raw) <= 30) {
            $raw = Str::title(mb_strtolower($raw));
        }

        // Reject names with mixed unusual characters (e.g., "VALY-MATEO*73")
        if (preg_match('/[*#@!$%^&()+=]+/u', $raw) === 1) {
            return null;
        }

        return $raw;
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
            '/(?:loved|love|enjoyed|enjoy|great|excellent|amazing|fantastic|wonderful|delicious|best|beautiful|perfect|recommend|priceless|hit|gem|favorite|favourite|outstanding|incredible|superb|impressive|lovely|tasty|fresh|cannot wait|can\'t wait|will be back|must try|must visit|hidden gem|blown away|exceeded|worth|definitely|absolutely|phenomenal|exceptional|spectacular|divine|heavenly|nice|stunning|friendly|adorat|ador|recomand|recomandăm|gustos|gustoase|delicios|delicioasă|generoase|reveni|revenit|plăcut|plăcută|plăcere|frumos|frumoasă|locație|perfectă|impecabil|impecabilă|excelent|excelentă|minunat|minunată|superb|superbă|multumit|mulțumit|mulțumită|love|adoramos|recomendo|maravilhoso|maravilhosa|ótimo|ótima|excelente|lindo|linda)/i',
            '/(?:(?:was|were|is|are)\s+(?:so\s+)?(?:good|great|amazing|excellent|fantastic|fabulous|delicious|perfect|wonderful|beautiful|incredible))/i',
            '/(?:(?:nice|beautiful|stunning|great|lovely|excellent|gorgeous|amazing)\s+(?:views?|view|rooftop|food|staff|service|atmosphere|location))/i',
        ];

        $improvementSignals = [
            '/(?:disappointed|disappointing|terrible|awful|horrible|worst|poor|bland|dry|overcooked|undercooked|tasteless|flavorless|flavourless|cold|stale|soggy|greasy|burnt|burned|tough|chewy|inedible|unpleasant|mediocre|underwhelming|overpriced|overrated|subpar|sub-par|lacked|lacking|needed|needs|should have|wish|wished|unfortunately|sadly|regrettably)/i',
            '/(?:(?:was|were|is|are)\s+(?:so\s+)?(?:bad|terrible|awful|horrible|poor|disgusting|gross|nasty|inedible|disappointing|underwhelming))/i',
        ];

        // Split on sentence boundaries and contrast words for better positive/improvement separation
        $sentences = preg_split('/(?<=[.!?])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $contrastSentences = [];
        foreach ($sentences as $sentence) {
            $parts = preg_split('/\s+(?:but|however|although|dar|insa|însă|totuși|pero|però|sin embargo|no obstante|mais|porém|però)\s+/ui', $sentence, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($parts as $part) {
                $contrastSentences[] = trim($part);
            }
        }
        $sentences = $contrastSentences;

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

    /**
     * Checks if review text highlights are used in the draft reply.
     * Uses fuzzy, multilingual detection with accent normalization.
     *
     * @param  array<int, string>  $positiveHighlights
     * @param  array<int, string>  $improvementHighlights
     */
    private function reviewTextHighlightsUsed(string $draftText, array $positiveHighlights, array $improvementHighlights): bool
    {
        $allHighlights = array_merge($positiveHighlights, $improvementHighlights);

        if ($allHighlights === []) {
            return false;
        }

        $normalizedDraft = $this->normalizeAccents(mb_strtolower($draftText));
        $matchCount = 0;

        foreach ($allHighlights as $highlight) {
            if (! is_string($highlight) || $highlight === '') {
                continue;
            }

            $words = array_filter(
                explode(' ', $this->normalizeAccents(mb_strtolower($highlight))),
                fn (string $w): bool => mb_strlen($w) >= 3,
            );

            if ($words === []) {
                continue;
            }

            $found = 0;
            foreach ($words as $word) {
                if (mb_stripos($normalizedDraft, $word) !== false) {
                    $found++;

                    continue;
                }
                $stem4 = mb_substr($word, 0, min(4, mb_strlen($word)));
                if (mb_strlen($stem4) >= 3 && mb_stripos($normalizedDraft, $stem4) !== false) {
                    $found++;
                }
            }

            if ($found / count($words) >= 0.6) {
                $matchCount++;
            }
        }

        return $matchCount >= (count($allHighlights) >= 4 ? (int) max(1, ceil(count($allHighlights) / 2)) : 1);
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
            'Service' => ['servire', 'serviciu', 'serviciul', 'personal', 'ospitalitate', 'ospătar', 'ospătari', 'chelner', 'chelneri', 'servicio', 'atención', 'servizio', 'personale', 'camerieri', 'atendimento', 'serviço', 'equipe', 'personnel', 'accueil', 'hizmet', 'service', 'staff', 'server', 'waitstaff', 'waiter', 'waitress', 'bartender', 'host', 'hostess'],
            'Food' => ['mâncare', 'preparate', 'bucătărie', 'porții', 'porție', 'gustos', 'gustoasă', 'gustoase', 'comida', 'cocina', 'platos', 'cibo', 'cucina', 'piatti', 'pratos', 'nourriture', 'cuisine', 'plats', 'yemek', 'mutfak', 'food', 'dish', 'dishes', 'meal', 'cuisine', 'taste', 'flavor', 'flavors', 'menu', 'plate', 'cooking', 'kitchen'],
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

        // English is always the default reply language.
        // The draft_text is always English, regardless of the review language.
        // Original-language replies are validated separately and stored in original_language_reply_text.
        // Do not flag English replies as language mismatches.
        if ($detectedLanguage === 'en' || $detectedLanguage === null) {
            return false;
        }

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

    /**
     * Find an exact duplicate actionable A reply within the same tenant and language.
     * Returns the review_id of the duplicate, or null.
     */
    private function findExactDuplicateActionableA(string $draftText, Review $review, ReviewReplyGenerationInput $input): ?int
    {
        $normalized = trim(Str::lower($draftText));

        if ($normalized === '') {
            return null;
        }

        // Rating-only reviews with no review text cannot have unique replies.
        // Exact duplicates are expected and treated as non-blocking warnings.
        if ($input->isLowInformationRatingOnly()) {
            return null;
        }

        $duplicate = ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', '!=', $review->id)
            ->whereIn('source', ['openai', 'openai_v2'])
            ->where('publish_status', '!=', ReviewReplyPublishStatus::PUBLISHED)
            ->whereNotNull('draft_text')
            ->whereRaw('LOWER(TRIM(draft_text)) = ?', [$normalized])
            ->orderBy('id')
            ->first();

        return $duplicate?->review_id;
    }

    /**
     * Build a repair instruction for exact duplicate detection.
     */
    private function buildDuplicateRepairInstruction(string $draftText, ReviewReplyGenerationInput $input, int $duplicateReviewId): string
    {
        $reviewText = $input->textUsedForReply ?: ($input->reviewText ?: '');
        $excerpt = mb_strlen($reviewText) > 300
            ? mb_substr($reviewText, 0, 300).chr(8230)
            : $reviewText;

        $instructions = [
            'Your reply is an exact duplicate of an existing reply for review #'.$duplicateReviewId.'.',
            'Rewrite completely differently. Vary the opening, body, and closing.',
            'Use different words and sentence structure.',
            'Review text: '.$excerpt,
        ];

        if ($input->supportedPositiveDetails !== []) {
            $instructions[] = 'Allowed positive details: '.implode(', ', array_slice($input->supportedPositiveDetails, 0, 3)).'.';
        }

        if ($input->supportedNegativeDetails !== []) {
            $instructions[] = 'Improvement points to acknowledge: '.implode(', ', array_slice($input->supportedNegativeDetails, 0, 2)).'.';
        }

        $instructions[] = 'Do NOT produce a generic fallback. Be specific to this review.';

        if ($input->isRatingOnly) {
            $instructions[] = 'This is a rating-only review with no text. The duplicate reply was: '.$draftText.'. You MUST produce a completely different reply. Use a different thank-you phrase, different structure, different closing. Do NOT repeat any part of the duplicated text.';
        }

        return implode(' ', $instructions);
    }

    /**
     * Build a highly constrained safe AI rewrite instruction for the third and final
     * AI attempt before deterministic fallback.
     */
    private function buildSafeAiRewriteInstruction(ReviewReplyGenerationInput $input, ReviewReplyQualityEvaluation $failedEvaluation): string
    {
        $reviewText = $input->textUsedForReply ?: ($input->reviewText ?: '');
        $rating = $input->rating ?? 0;
        $language = $input->language ?? 'en';

        $instructions = [
            'FINAL ATTEMPT. Your previous replies were rejected. Write a minimal safe reply.',
            'Keep it 1-3 sentences. Be genuine and human.',
            'Use only facts explicitly present in the review text below.',
            'Never invent details about food, service, atmosphere, wait time, or price unless explicitly in the review.',
        ];

        if ($reviewText !== '') {
            $excerpt = mb_strlen($reviewText) > 400
                ? mb_substr($reviewText, 0, 400).chr(8230)
                : $reviewText;
            $instructions[] = "Review text: {$excerpt}";
        }

        // Allowed safe facts
        $safeAllowed = array_values(array_unique(array_merge(
            $input->supportedPositiveDetails,
            $input->supportedNegativeDetails,
        )));
        if ($safeAllowed !== []) {
            $instructions[] = 'Allowed facts ONLY: '.implode(', ', array_slice($safeAllowed, 0, 5)).'.';
        }

        // Specifically banned terms from failed evaluation
        $failedReasons = $failedEvaluation->reasons;
        if (in_array('invented_topic', $failedReasons, true) || in_array('unsupported_topics', $failedReasons, true)) {
            $unsupported = $failedEvaluation->unsupportedTermsFound;
            if ($unsupported !== []) {
                $instructions[] = 'STRICTLY FORBIDDEN terms: '.implode(', ', array_unique($unsupported)).'.';
            }
            $instructions[] = 'If a term is not in the review text or allowed facts, do NOT mention it.';
        }

        if (in_array('repetitive_template', $failedReasons, true) || in_array('generic_stale_template', $failedReasons, true)) {
            $instructions[] = 'Avoid ALL generic closings. Do NOT use "we hope to welcome you back soon" or "thank you for the wonderful feedback." Use unique phrasing.';
        }

        if (in_array('exact_duplicate_actionable', $failedReasons, true)) {
            $instructions[] = 'Your reply matches an existing reply exactly. Write something completely different.';
        }

        // Sentiment guidance
        if ($rating >= 4) {
            $instructions[] = 'This is a positive review. Be appreciative and warm.';
        } elseif ($rating <= 2) {
            $instructions[] = 'This is a negative review. Be empathetic and sincere. Acknowledge concerns without admitting fault.';
        } else {
            $instructions[] = 'This is a mixed or neutral review. Balance appreciation with acknowledgment of concerns.';
        }

        $instructions[] = 'Language: '.$language.'. Use natural, correct '.$language.'.';
        $instructions[] = 'Do NOT use template phrases like "thank you for sharing your feedback" or "we hope to welcome you back soon."';

        return implode(' ', $instructions);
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
    /**
     * Check if review text contains complaint/negative signal words.
     * Used to prevent "wonderful feedback" fallback for reviews with complaints.
     */
    private function reviewTextHasComplaintWords(string $lowerReviewText): bool
    {
        $complaintPatterns = [
            '/\b(slow|poor|mediocre|disappoint|bad|terrible|awful|horrible|worst|not|won\'t|never|sorry|bland|dry|cold|overcooked|undercooked|tasteless|flavorless|flavourless|stale|soggy|greasy|burnt|burned|tough|chewy|inedible|unpleasant|underwhelming|overpriced|overrated|subpar|sub-par|lacked|lacking|needed|needs|should have|wish|wished)\b/ui',
            '/\b(unfortunately|sadly|regrettably)\b/ui',
            '/\b(slow|poor|mediocre|disappoint|bad|terrible|awful|horrible|worst|not|won\'t|never|sorry|bland|dry|cold|overcooked|undercooked|tasteless|flavorless|flavourless|stale|soggy|greasy|burnt|burned|tough|chewy|inedible|unpleasant|underwhelming|overpriced|overrated|subpar|sub-par|lacked|lacking|needs|should have|wish|wished)\b/ui',
            '/\b(but|however|although|dar|ins[ăa]|totu[șs]i|pero|mais|por[eé]m)\b.+\b(slow|poor|mediocre|disappoint|bad|terrible|awful|horrible|worst|not|sorry|bland|dry|cold|overcooked|undercooked|tasteless|stale|soggy|greasy|burnt|burned|lacked|lacking|needs|should have|irritating|overpriced|overrated|subpar)\b/ui',
        ];

        foreach ($complaintPatterns as $pattern) {
            if (preg_match($pattern, $lowerReviewText) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unified fallback: uses rating-only variant pool for rating-only reviews,
     * safeSimpleFallbackDraft for text reviews.
     */
    private function buildFallbackDraft(ReviewReplyGenerationInput $input): string
    {
        if ($input->isRatingOnly) {
            return $this->ratingOnlyFallbackVariant($input);
        }

        return $this->safeSimpleFallbackDraft($input);
    }

    private function safeSimpleFallbackDraft(ReviewReplyGenerationInput $input): string
    {
        $language = strtolower((string) ($input->language ?? $input->originalLanguage ?? 'en'));
        $contactLine = $this->fallbackContactSuffix($input);
        // English is always the default suggested reply language.
        $languageCode = 'en';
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
            // Downgrade to mixed if review text contains complaint words
            $reviewText = Str::lower($input->textUsedForReply ?: $input->reviewText ?: '');
            if ($this->reviewTextHasComplaintWords($reviewText)) {
                return match ($languageCode) {
                    'ro' => 'Vă mulțumim pentru feedback. Apreciem aspectele pozitive menționate și luăm în serios observațiile dvs.'.$contactLine,
                    'es' => 'Gracias por sus comentarios. Apreciamos los aspectos positivos y tomamos en serio sus observaciones.'.$contactLine,
                    'fr' => 'Merci pour votre retour. Nous apprécions les points positifs et prenons vos remarques au sérieux.'.$contactLine,
                    'de' => 'Vielen Dank für Ihr Feedback. Wir schätzen die positiven Aspekte und nehmen Ihre Anmerkungen ernst.'.$contactLine,
                    'it' => 'Grazie per il feedback. Apprezziamo gli aspetti positivi e prendiamo sul serio le tue osservazioni.'.$contactLine,
                    'pt' => 'Obrigado pelo feedback. Valorizamos os aspetos positivos e levamos a sério as suas observações.'.$contactLine,
                    default => 'Thank you for sharing your feedback. We appreciate the positive points mentioned and take your observations seriously.'.$contactLine,
                };
            }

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
        // English is always the default suggested reply language.
        $languageCode = 'en';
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

        // For low-rating rating-only reviews, do not mention specific aspect categories
        // (Food/Service/Atmosphere) since there is no review text to ground them.
        if ($safeFoodLabels !== [] && ! $isLowRating) {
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
            'import_source' => $options['import_source'] ?? null,
            'generator' => $options['generator'] ?? 'central_ai_reply_service',
            'google_api_calls' => (int) ($options['google_api_calls'] ?? 0),
            'failure_reason' => $generationMetadata['failure_reason'],
            'fallback_reason' => $generationMetadata['fallback_reason'],
            'evaluator_passed' => $generationMetadata['quality_evaluation']['passed'] ?? null,
            'evaluator_score' => $generationMetadata['quality_evaluation']['score'] ?? null,
            'evaluator_hard_failures' => $generationMetadata['quality_evaluation']['hard_failures'] ?? [],
            'evaluator_warnings' => $generationMetadata['quality_evaluation']['warnings'] ?? [],
            'rejected_provider_reply_internal' => $generationMetadata['rejected_provider_reply'] ?? null,
            'local_variant_used' => $generationMetadata['local_variant_used'],
            'provider_rejected_reason' => $generationMetadata['provider_rejected_reason'],
            'validation_failed_reason' => $generationMetadata['fallback_reason'],
            'ai_generation_attempt_count' => $generationMetadata['ai_generation_attempt_count'] ?? 0,
            'ai_generation_repair_attempt_count' => $generationMetadata['ai_generation_repair_attempt_count'] ?? 0,
            'accepted_attempt_number' => $generationMetadata['accepted_attempt_number'] ?? 0,
            'rejected_attempt_count' => $generationMetadata['rejected_attempt_count'] ?? 0,
            'rejected_attempt_reasons' => $generationMetadata['rejected_attempt_reasons'] ?? [],
            'final_failure_category' => $generationMetadata['final_failure_category'] ?? null,
            'provider_call_succeeded' => $generationMetadata['provider_call_succeeded'] ?? false,
            'provider_output_accepted' => $generationMetadata['provider_output_accepted'] ?? false,
            'attempted_provider_name' => $generationMetadata['attempted_provider_name'] ?? null,
            'attempted_model' => $generationMetadata['attempted_model'] ?? null,
            'quality_retry_attempted' => $generationMetadata['quality_retry_attempted'],
            'quality_retry_succeeded' => $generationMetadata['quality_retry_succeeded'],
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
            'language_quality_obvious_broken_grammar' => $generationMetadata['language_quality_obvious_broken_grammar'] ?? false,
            'language_quality_mixed_language' => $generationMetadata['language_quality_mixed_language'] ?? false,
            'language_quality_corrupted_diacritics' => $generationMetadata['language_quality_corrupted_diacritics'] ?? false,
            'language_quality_placeholder' => $generationMetadata['language_quality_placeholder'] ?? false,
            'language_quality_normalized' => $generationMetadata['language_quality_normalized'] ?? false,
            'language_quality_corrections' => $generationMetadata['language_quality_corrections'] ?? [],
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
            'review_aspects_available_values' => $generationMetadata['review_aspects_available_values'] ?? [],
            'review_aspects_used' => $generationMetadata['review_aspects_used'],
            'review_aspects_used_labels' => $generationMetadata['review_aspects_used_labels'],
            'prompt_included_review_aspects' => $generationMetadata['prompt_included_review_aspects'],
            'safe_review_aspects_present' => $generationMetadata['safe_review_aspects_present'] ?? false,
            'weak_metadata_aspects_present' => $generationMetadata['weak_metadata_aspects_present'] ?? false,
            'prompt_included_safe_review_aspects' => $generationMetadata['prompt_included_safe_review_aspects'] ?? false,
            'prompt_included_weak_metadata_context' => $generationMetadata['prompt_included_weak_metadata_context'] ?? false,
            'review_text_positive_highlights' => $generationMetadata['review_text_positive_highlights'] ?? [],
            'review_text_improvement_highlights' => $generationMetadata['review_text_improvement_highlights'] ?? [],
            'prompt_included_review_text_highlights' => $generationMetadata['prompt_included_review_text_highlights'] ?? false,
            'review_text_highlights_used' => $generationMetadata['review_text_highlights_used'] ?? false,
            'suggested_reply_hidden_for_published' => $this->reviewHasOwnerAnswer($review),
            'romanian_missing_auxiliary' => $generationMetadata['romanian_missing_auxiliary'] ?? false,
            'romanian_broken_ne_hyphen' => $generationMetadata['romanian_broken_ne_hyphen'] ?? false,
            'original_language_reply_provider_succeeded' => $generationMetadata['original_language_reply_provider_succeeded'] ?? false,
            'original_language_reply_evaluator_passed' => $generationMetadata['original_language_reply_evaluator_passed'] ?? null,
            'original_language_reply_fallback_reason' => $generationMetadata['original_language_reply_fallback_reason'] ?? null,
            'ai_reply_setting_source' => $aiReplySettings->source,
            'generation_trigger' => $options['generation_trigger'] ?? null,
            'ai_enabled_resolved' => $aiReplySettings->enabled,
            'ai_disabled_reason' => ! ($generationMetadata['provider_attempted'] ?? false) ? ($generationMetadata['fallback_reason'] ?? null) : null,
            'ai_enabled_source' => match ($aiReplySettings->source) {
                'config' => 'env',
                'tenant' => 'tenant',
                'location' => 'location',
                default => 'default',
            },
            'force_used' => (bool) ($options['force'] ?? false) || ((bool) ($options['ai'] ?? false) && ! $aiReplySettings->enabled),
            'ai_setting_enabled' => $aiReplySettings->enabled,
            'ai_setting_source' => match ($aiReplySettings->source) {
                'config' => 'env',
                'tenant' => 'tenant',
                'location' => 'location',
                default => 'default',
            },
            'ai_attempt_allowed' => ($generationMetadata['provider_attempted'] ?? false),
            'ai_attempt_reason' => match (true) {
                ($options['ai'] ?? false) && ! $aiReplySettings->enabled => 'forced_manual',
                ($generationMetadata['provider_attempted'] ?? false) => 'enabled',
                ($options['no_ai'] ?? false) => 'disabled_by_option',
                ! $aiReplySettings->globalEnabled => 'disabled',
                ! $aiReplySettings->enabled => 'disabled',
                empty($aiReplySettings->model) => 'missing_model',
                default => $generationMetadata['fallback_reason'] ?? 'provider_not_configured',
            },
            'seo_mode' => $aiReplySettings->seoMode,
            'approval_mode' => $aiReplySettings->approvalMode,
            'ai_reply_settings' => $generationMetadata['ai_reply_settings'],
            'generator_context' => $this->generatorContext($brandVoice, $aiReplySettings),
            'safety_flags' => $generationResult->safetyFlags,
            'generator_metadata' => $generationResult->metadata,
            /*
             * Step 25C — provenance of the review-reply intelligence engine
             * (engine, version, provider, model, relationship goal, CTA
             * strategy, attempts, READY/REVISE decisions, selector use, context
             * warnings, quality-director decision). Internal audit data; it is
             * not exposed in the customer UI.
             */
            'review_reply_intelligence' => $generationResult->metadata['intelligence'] ?? null,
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
