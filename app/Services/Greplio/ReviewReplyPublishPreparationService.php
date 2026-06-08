<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\BrandVoiceSetting;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

class ReviewReplyPublishPreparationService
{
    public function __construct(
        private readonly AiReplySettingsResolver $aiReplySettingsResolver,
        private readonly ReviewReplyProviderCapabilityService $providerCapabilityService,
    ) {}

    /**
     * @throws AuthorizationException
     */
    public function markReadyToPublish(ReviewReplyDraft $draft, User $user, bool $force = false): ReviewReplyDraft
    {
        $this->authorizeDraftUser($draft, $user);

        $reason = $this->publishBlockReason($draft, $force);

        if ($reason !== null) {
            return $this->blockPublish($draft, $reason, $user);
        }

        $fromStatus = $draft->publish_status ?: ReviewReplyPublishStatus::NOT_READY;
        $draft->loadMissing('location');
        $capability = $this->providerCapabilityService->capability('google', $draft->location);

        $draft->update([
            'publish_status' => ReviewReplyPublishStatus::READY_TO_PUBLISH,
            'approved_for_publish_at' => now(),
            'approved_for_publish_by' => $user->id,
            'publish_blocked_reason' => null,
            'published_at' => null,
            'published_by' => null,
            'external_publish_reference' => null,
            'publish_metadata' => [
                'prepared_by' => 'review_reply_publish_preparation_v1',
                'provider_capability' => $capability,
                'external_publish_attempted' => false,
            ],
        ]);

        $this->recordEvent(
            $draft->refresh(),
            ReviewReplyDraftEventType::READY_TO_PUBLISH,
            $fromStatus,
            ReviewReplyPublishStatus::READY_TO_PUBLISH,
            'Draft marked ready for future publishing.',
            $user,
            ['provider_capability' => $capability],
        );

        return $draft->refresh();
    }

    public function blockPublish(ReviewReplyDraft $draft, string $reason, ?User $user = null): ReviewReplyDraft
    {
        $fromStatus = $draft->publish_status ?: ReviewReplyPublishStatus::NOT_READY;
        $safeReason = $this->safeReason($reason);

        $draft->update([
            'publish_status' => ReviewReplyPublishStatus::PUBLISH_BLOCKED,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => $safeReason,
            'published_at' => null,
            'published_by' => null,
            'external_publish_reference' => null,
            'publish_metadata' => [
                'prepared_by' => 'review_reply_publish_preparation_v1',
                'external_publish_attempted' => false,
                'blocked_reason' => $safeReason,
            ],
        ]);

        $this->recordEvent(
            $draft->refresh(),
            ReviewReplyDraftEventType::PUBLISH_BLOCKED,
            $fromStatus,
            ReviewReplyPublishStatus::PUBLISH_BLOCKED,
            $safeReason,
            $user,
            ['blocked_reason' => $safeReason],
        );

        return $draft->refresh();
    }

    public function unmarkReadyToPublish(ReviewReplyDraft $draft, ?User $user = null): ReviewReplyDraft
    {
        $fromStatus = $draft->publish_status ?: ReviewReplyPublishStatus::NOT_READY;

        $draft->update([
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'approved_for_publish_at' => null,
            'approved_for_publish_by' => null,
            'publish_blocked_reason' => null,
            'published_at' => null,
            'published_by' => null,
            'external_publish_reference' => null,
            'publish_metadata' => [
                'prepared_by' => 'review_reply_publish_preparation_v1',
                'external_publish_attempted' => false,
            ],
        ]);

        $this->recordEvent(
            $draft->refresh(),
            ReviewReplyDraftEventType::PUBLISH_UNMARKED,
            $fromStatus,
            ReviewReplyPublishStatus::NOT_READY,
            'Draft unmarked from future publishing.',
            $user,
        );

        return $draft->refresh();
    }

    /**
     * @return array{can_mark_ready: bool, reason: ?string}
     */
    public function evaluate(ReviewReplyDraft $draft, bool $force = false): array
    {
        $reason = $this->publishBlockReason($draft, $force);

        return [
            'can_mark_ready' => $reason === null,
            'reason' => $reason,
        ];
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeDraftUser(ReviewReplyDraft $draft, User $user): void
    {
        $draft->loadMissing('tenant');

        if ($draft->tenant === null || ! $user->canAccessTenant($draft->tenant)) {
            throw new AuthorizationException('You are not authorized to prepare this review reply draft for publishing.');
        }
    }

    private function publishBlockReason(ReviewReplyDraft $draft, bool $force): ?string
    {
        $draft->loadMissing(['review', 'tenant']);

        if (in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)) {
            return 'draft_rejected_or_archived';
        }

        if ($draft->status !== ReviewReplyDraftStatus::APPROVED) {
            return $this->isHighOrCriticalRisk($draft) ? 'high_or_critical_risk_requires_approval' : 'draft_not_approved';
        }

        if (trim((string) $draft->draft_text) === '') {
            return 'empty_draft_text';
        }

        if ($draft->review !== null && $this->reviewHasOwnerAnswer($draft) && ! $force) {
            return 'review_already_has_owner_answer';
        }

        return $this->safetyBlockReason($draft);
    }

    private function safetyBlockReason(ReviewReplyDraft $draft): ?string
    {
        $draftText = str($draft->draft_text)->lower()->toString();

        if (preg_match('/https?:\/\/|www\./i', $draft->draft_text) === 1) {
            return 'contains_url';
        }

        if (preg_match('/\b(ai|artificial intelligence|chatgpt|openai)\b/i', $draft->draft_text) === 1) {
            return 'contains_ai_or_internal_wording';
        }

        foreach (['risk score', 'risk level', 'internal analysis', 'sentiment'] as $phrase) {
            if (str_contains($draftText, $phrase)) {
                return 'contains_ai_or_internal_wording';
            }
        }

        foreach (['dataforseo', 'provider raw', 'raw provider', 'provider_raw_payload', 'provider_raw_payloads', 'payload_json', 'api key', 'authorization header'] as $phrase) {
            if (str_contains($draftText, $phrase)) {
                return 'contains_raw_provider_or_secret_wording';
            }
        }

        foreach ($this->forbiddenPhrases($draft) as $phrase) {
            if ($phrase !== '' && str_contains($draftText, str($phrase)->lower()->toString())) {
                return 'contains_forbidden_phrase';
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function forbiddenPhrases(ReviewReplyDraft $draft): array
    {
        $phrases = [];

        if ($draft->review !== null) {
            $settings = $this->aiReplySettingsResolver->resolveForReview($draft->review);
            $phrases = array_merge($phrases, $settings->forbiddenPhrases);
        }

        if ($draft->tenant !== null) {
            $brandVoice = BrandVoiceSetting::query()
                ->where('tenant_id', $draft->tenant_id)
                ->first();

            $phrases = array_merge($phrases, $brandVoice?->forbidden_phrases ?? []);
        }

        return array_values(array_unique(array_filter(array_map(
            fn (mixed $phrase): string => trim((string) $phrase),
            $phrases,
        ))));
    }

    private function isHighOrCriticalRisk(ReviewReplyDraft $draft): bool
    {
        return in_array($draft->risk_level, ['high', 'critical'], true);
    }

    private function reviewHasOwnerAnswer(ReviewReplyDraft $draft): bool
    {
        return (bool) $draft->review?->is_answered
            || (bool) $draft->review?->has_owner_answer
            || filled($draft->review?->owner_answer)
            || filled($draft->review?->owner_reply_text);
    }

    private function safeReason(string $reason): string
    {
        $safeReason = str($reason)
            ->replaceMatches('/https?:\/\/\S+|www\.\S+/i', '[url removed]')
            ->squish()
            ->limit(255, '')
            ->toString();

        foreach (['api key', 'authorization', 'bearer', 'token', 'secret', 'cookie', 'provider_raw_payload', 'payload_json', 'prompt'] as $unsafeTerm) {
            if (str_contains(str($safeReason)->lower()->toString(), $unsafeTerm)) {
                return 'manual_block';
            }
        }

        return $safeReason !== '' ? $safeReason : 'manual_block';
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordEvent(ReviewReplyDraft $draft, string $eventType, ?string $fromStatus, ?string $toStatus, ?string $message, ?User $user = null, array $metadata = []): void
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
            'metadata' => $metadata,
        ]);
    }
}
