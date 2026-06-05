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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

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
        $draftText = $this->generateDraftText($review, $analysisResult, $brandVoice, $strategy);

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
            'draft_text' => $draftText,
            'generator_slug' => 'rule_based_v1',
            'source' => 'rule_based_v1',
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
            'metadata' => $this->metadata($review, $analysisResult, $brandVoice, $riskAlert),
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

    private function generateDraftText(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, string $strategy): string
    {
        $topic = $this->humanizedFirst($analysisResult?->topics ?? []);
        $complaint = $this->humanizedFirst($analysisResult?->complaint_categories ?? []);
        $praise = $this->humanizedFirst($analysisResult?->praise_categories ?? []);
        $tonePrefix = $this->tonePrefix($brandVoice);

        $draft = match ($strategy) {
            'deescalate_risk' => 'Thank you for bringing this to our attention. We are sorry to hear about your experience. We would like the right team to review this carefully and follow up through the appropriate channel.',
            'address_complaint' => 'Thank you for sharing your feedback. We are sorry the '.($complaint ?: $topic ?: 'experience').' affected your visit. We will share this with the local team so they can keep improving the experience.',
            'thank_positive' => 'Thank you for the kind review. We are glad you enjoyed the '.($praise ?: $topic ?: 'experience').', and we appreciate you taking the time to share your experience.',
            'invite_follow_up' => 'Thank you for taking the time to share your feedback. We appreciate hearing about your experience and will share it with the local team.',
            'acknowledge_owner_replied' => 'Thank you again for sharing your feedback. Our team has already responded and appreciates the opportunity to follow up.',
            default => 'Thank you for taking the time to share your feedback. We appreciate hearing about your experience.',
        };

        return $this->sanitize(trim($tonePrefix.$draft), $brandVoice);
    }

    private function tonePrefix(?BrandVoiceSetting $brandVoice): string
    {
        return match ($brandVoice?->tone) {
            'warm', 'friendly' => '',
            'professional', 'legal-safe', 'healthcare-safe' => '',
            default => '',
        };
    }

    private function sanitize(string $draft, ?BrandVoiceSetting $brandVoice): string
    {
        foreach ($this->blockedPhrases($brandVoice) as $phrase) {
            $draft = str_ireplace($phrase, '', $draft);
        }

        $draft = preg_replace('/https?:\/\/\S+/i', '', $draft) ?? $draft;
        $draft = preg_replace('/\s+/', ' ', $draft) ?? $draft;

        return trim(Str::limit($draft, 1000, ''));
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

    /**
     * @param  array<int, mixed>  $values
     */
    private function humanizedFirst(array $values): ?string
    {
        $value = collect($values)->first(fn (mixed $item): bool => filled($item));

        return filled($value) ? str((string) $value)->replace('_', ' ')->lower()->toString() : null;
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
    private function metadata(Review $review, ?ReviewAnalysisResult $analysisResult, ?BrandVoiceSetting $brandVoice, ?ReviewRiskAlert $riskAlert): array
    {
        return [
            'source' => 'rule_based_v1',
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
