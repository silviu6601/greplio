<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyDraftStatus;
use App\Models\BrandVoiceSetting;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationInput;
use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationResult;
use App\Services\Greplio\ReviewReplies\ReviewReplyGeneratorResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ReviewReplyDraftService
{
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

    public function __construct(
        private BrandVoiceSettingsService $brandVoiceSettingsService,
        private ReviewReplyGeneratorResolver $reviewReplyGeneratorResolver,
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
     * Generates a safe reply draft preview without writing ReviewReplyDraft or task records.
     *
     * @param  array<string, mixed>  $options
     * @return array{draft_text: string, provider: string, model: ?string, prompt_version: string, fallback_used: bool, ai_attempted: bool, risk_level: ?string, sentiment: ?string, reply_strategy: string, requires_approval: bool}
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
        $strategy = $this->replyStrategy($review, $analysisResult);
        $requiresApproval = $this->requiresApproval($review, $analysisResult);
        $generation = $this->generateDraft($review, $analysisResult, $brandVoice, $strategy, $requiresApproval, $options);
        $generationResult = $generation['result'];
        $generationMetadata = $generation['metadata'];

        return [
            'draft_text' => $generation['draft_text'],
            'provider' => $generationResult->provider,
            'model' => $generationResult->model,
            'prompt_version' => $generationResult->promptVersion,
            'fallback_used' => (bool) $generationMetadata['fallback_used'],
            'ai_attempted' => (bool) $generationMetadata['ai_attempted'],
            'risk_level' => $analysisResult?->risk_level,
            'sentiment' => $analysisResult?->sentiment ?? $review->sentiment,
            'reply_strategy' => $strategy,
            'requires_approval' => $requiresApproval,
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

        if (! $analysisResult->reply_needed && ! $force) {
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

        $draft->update([
            'status' => ReviewReplyDraftStatus::APPROVED,
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function reject(ReviewReplyDraft $draft, User $user, Tenant $tenant, ?string $reason = null): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'status' => ReviewReplyDraftStatus::REJECTED,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);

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
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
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
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function markNeedsChanges(ReviewReplyDraft $draft, User $user, Tenant $tenant, ?string $reason = null): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'status' => ReviewReplyDraftStatus::NEEDS_CHANGES,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);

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
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function updateDraftText(ReviewReplyDraft $draft, User $user, Tenant $tenant, string $draftText): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);

        $draft->update([
            'draft_text' => $this->sanitize($draftText, null),
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'approved_by_user_id' => null,
            'approved_at' => null,
        ]);

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function regenerate(ReviewReplyDraft $draft, User $user, Tenant $tenant): ReviewReplyDraft
    {
        $this->authorizeDraftForTenant($draft, $user, $tenant);
        $draft->loadMissing(['analysisResult', 'review']);

        if ($draft->analysisResult !== null) {
            return $this->createOrUpdateDraftFromAnalysis($draft->analysisResult, force: true) ?? $draft->refresh();
        }

        return $this->createDraftForReview($draft->review, ['force' => true]) ?? $draft->refresh();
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
     * @param  array<string, mixed>  $options
     */
    private function createOrUpdateDraft(Review $review, ?ReviewAnalysisResult $analysisResult, ?ReviewRiskAlert $riskAlert, bool $force, array $options): ?ReviewReplyDraft
    {
        $review->loadMissing('tenant');
        $brandVoice = $this->brandVoiceSetting($review, $options);
        $strategy = $this->replyStrategy($review, $analysisResult);
        $requiresApproval = $this->requiresApproval($review, $analysisResult);
        $status = $this->draftStatus($review, $analysisResult);
        $generation = $this->generateDraft($review, $analysisResult, $brandVoice, $strategy, $requiresApproval, $options);
        $generationResult = $generation['result'];

        $draft = ReviewReplyDraft::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->first();

        if ($draft !== null && $draft->status === ReviewReplyDraftStatus::APPROVED && ! $force) {
            return $draft;
        }

        if ($draft !== null && $analysisResult !== null && $draft->review_analysis_result_id === $analysisResult->id && ! $force) {
            return $draft;
        }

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
            'language' => $analysisResult?->detected_language ?? $review->original_language,
            'risk_level' => $analysisResult?->risk_level,
            'sentiment' => $analysisResult?->sentiment ?? $review->sentiment,
            'reply_strategy' => $strategy,
            'requires_approval' => $requiresApproval,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
            'metadata' => $this->metadata($review, $analysisResult, $brandVoice, $riskAlert, $generationResult, $generation['metadata']),
        ];

        if ($draft === null) {
            $draft = ReviewReplyDraft::query()->create($attributes);
        } else {
            $draft->update($attributes);
        }

        $this->createOrUpdateTask($draft->refresh(), $analysisResult);

        return $draft->refresh();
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

    private function requiresApproval(Review $review, ?ReviewAnalysisResult $analysisResult): bool
    {
        if (in_array($analysisResult?->risk_level, ['medium', 'high', 'critical'], true)) {
            return true;
        }

        if ((int) $review->rating <= 3) {
            return true;
        }

        return true;
    }

    private function draftStatus(Review $review, ?ReviewAnalysisResult $analysisResult): string
    {
        if (in_array($analysisResult?->risk_level, ['medium', 'high', 'critical'], true) || (int) $review->rating <= 3) {
            return ReviewReplyDraftStatus::NEEDS_APPROVAL;
        }

        return ReviewReplyDraftStatus::PENDING_REVIEW;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{draft_text: string, result: ReviewReplyGenerationResult, metadata: array<string, mixed>}
     */
    private function generateDraft(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, string $strategy, bool $requiresApproval, array $options): array
    {
        $input = $this->generationInput($review, $analysisResult, $brandVoice, $strategy, $requiresApproval);
        $provider = $this->resolveGenerator($options);
        $aiAttempted = $provider->providerSlug() === 'openai_v2';
        $fallbackUsed = false;
        $failureReason = null;

        try {
            $result = $provider->generate($input);
        } catch (Throwable $exception) {
            Log::warning('Review reply generator failed; falling back to rule-based draft.', [
                'provider' => $provider->providerSlug(),
                'tenant_id' => $input->tenantId,
                'location_id' => $input->locationId,
                'review_id' => $input->reviewId,
                'risk_level' => $input->riskLevel,
                'failure_reason' => $this->safeFailureReason($exception),
            ]);

            $result = $this->reviewReplyGeneratorResolver->fallback()->generate($input);
            $aiAttempted = $aiAttempted || $provider->providerSlug() !== 'rule_based_v1';
            $fallbackUsed = true;
            $failureReason = $this->safeFailureReason($exception);
        }

        return [
            'draft_text' => $this->sanitize($result->draftText, $brandVoice),
            'result' => $result,
            'metadata' => [
                'ai_attempted' => $aiAttempted,
                'ai_failed' => $fallbackUsed,
                'fallback_used' => $fallbackUsed,
                'failure_reason' => $failureReason,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveGenerator(array $options): ReviewReplyGeneratorInterface
    {
        return $this->reviewReplyGeneratorResolver->resolve(
            providerOverride: filled($options['provider'] ?? null) ? (string) $options['provider'] : null,
            forceAi: (bool) ($options['ai'] ?? false),
            forceRuleBased: (bool) ($options['no_ai'] ?? false),
        );
    }

    private function generationInput(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, string $strategy, bool $requiresApproval): ReviewReplyGenerationInput
    {
        $review->loadMissing('location');

        return new ReviewReplyGenerationInput(
            tenantId: (int) $review->tenant_id,
            locationId: (int) $review->location_id,
            reviewId: (int) $review->id,
            locationName: $this->safeText($review->location?->name),
            rating: $review->rating === null ? null : (int) $review->rating,
            reviewText: $this->safeText($review->review_text),
            originalLanguage: $this->safeText($review->original_language),
            sentiment: $this->safeText($analysisResult?->sentiment ?? $review->sentiment),
            riskLevel: $this->safeText($analysisResult?->risk_level),
            riskScore: $analysisResult?->risk_score === null ? null : (int) $analysisResult->risk_score,
            replyNeeded: (bool) ($analysisResult?->reply_needed ?? true),
            topics: $this->safeStringList($analysisResult?->topics ?? []),
            complaintCategories: $this->safeStringList($analysisResult?->complaint_categories ?? []),
            praiseCategories: $this->safeStringList($analysisResult?->praise_categories ?? []),
            reviewHighlights: $this->safeArray($analysisResult?->review_highlights ?? []),
            hasOwnerAnswer: $this->reviewHasOwnerAnswer($review),
            recommendedAction: $this->safeText($analysisResult?->recommended_action),
            brandVoiceTone: $this->safeText($brandVoice?->tone),
            brandVoiceStyle: $this->safeText($brandVoice?->summary()),
            language: $this->safeText($analysisResult?->detected_language ?? $review->original_language),
            requiresApproval: $requiresApproval,
            replyStrategy: $strategy,
        );
    }

    private function sanitize(string $draft, ?BrandVoiceSetting $brandVoice): string
    {
        foreach ($this->blockedPhrases($brandVoice) as $phrase) {
            $draft = str_ireplace($phrase, '', $draft);
        }

        $draft = preg_replace('/https?:\/\/\S+/i', '', $draft) ?? $draft;
        $draft = preg_replace('/\bAI\b/i', '', $draft) ?? $draft;
        $draft = preg_replace('/\s+/', ' ', $draft) ?? $draft;

        return trim(Str::limit($draft, (int) config('services.greplio.ai_reply_max_length', 900), ''));
    }

    /**
     * @return array<int, string>
     */
    private function blockedPhrases(?BrandVoiceSetting $brandVoice): array
    {
        return array_values(array_filter(array_unique(array_merge(
            $this->blockedPhrases,
            $brandVoice?->forbidden_phrases ?? [],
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

    private function safeFailureReason(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof ConnectionException => 'connection_error',
            $exception instanceof RequestException => 'provider_error',
            default => 'generation_error',
        };
    }

    private function reviewHasOwnerAnswer(Review $review): bool
    {
        return $review->has_owner_answer
            || $review->is_answered
            || filled($review->owner_answer)
            || filled($review->owner_reply_text);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  array<string, mixed>  $generationMetadata
     * @return array<string, mixed>
     */
    private function metadata(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, ?ReviewRiskAlert $riskAlert, ReviewReplyGenerationResult $generationResult, array $generationMetadata): array
    {
        return [
            'source' => $generationResult->provider,
            'provider' => $generationResult->provider,
            'model' => $generationResult->model,
            'prompt_version' => $generationResult->promptVersion,
            'ai_attempted' => $generationMetadata['ai_attempted'],
            'ai_failed' => $generationMetadata['ai_failed'],
            'fallback_used' => $generationMetadata['fallback_used'],
            'failure_reason' => $generationMetadata['failure_reason'],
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
            throw new \InvalidArgumentException('Review analysis result tenant/location relationship is inconsistent.');
        }
    }
}
