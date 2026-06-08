<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

class ReviewReplyManualPublishService
{
    public function __construct(
        private readonly ReviewOriginalUrlService $reviewOriginalUrlService,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     *
     * @throws AuthorizationException
     */
    public function markManuallyPublished(ReviewReplyDraft $draft, User $user, array $metadata = []): ReviewReplyDraft
    {
        $this->authorizeDraftUser($draft, $user);
        $this->assertPublishable($draft, (bool) ($metadata['force'] ?? false));

        $draft->loadMissing('review');
        $fromStatus = $draft->publish_status ?: ReviewReplyPublishStatus::NOT_READY;
        $hasOriginalReviewUrl = $draft->review !== null && $this->reviewOriginalUrlService->hasSafeUrl($draft->review);

        $draft->update([
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'published_at' => now(),
            'published_by' => $user->id,
            'external_publish_reference' => 'manual',
            'publish_blocked_reason' => null,
            'publish_metadata' => [
                'method' => 'manual',
                'original_review_url_present' => $hasOriginalReviewUrl,
                'external_publish_attempted' => false,
            ],
        ]);

        $this->recordEvent(
            $draft->refresh(),
            ReviewReplyDraftEventType::MANUALLY_PUBLISHED,
            $fromStatus,
            ReviewReplyPublishStatus::PUBLISHED,
            'Draft marked as manually published.',
            $user,
            [
                'method' => 'manual',
                'has_original_review_url' => $hasOriginalReviewUrl,
            ],
        );

        return $draft->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function markCopied(ReviewReplyDraft $draft, ?User $user = null): void
    {
        $draft = $draft->fresh() ?? $draft;

        if ($user !== null) {
            $this->authorizeDraftUser($draft, $user);
        }

        $draft->loadMissing('review');

        $this->recordEvent(
            $draft,
            ReviewReplyDraftEventType::DRAFT_COPIED,
            $draft->publish_status,
            $draft->publish_status,
            'Draft copied for manual reply workflow.',
            $user,
            [
                'has_original_review_url' => $draft->review !== null && $this->reviewOriginalUrlService->hasSafeUrl($draft->review),
                'method' => 'manual',
            ],
        );
    }

    /**
     * @throws AuthorizationException
     */
    public function markOriginalReviewOpened(ReviewReplyDraft $draft, ?User $user = null): void
    {
        if ($user !== null) {
            $this->authorizeDraftUser($draft, $user);
        }

        $draft->loadMissing('review');

        $this->recordEvent(
            $draft,
            ReviewReplyDraftEventType::ORIGINAL_REVIEW_OPENED,
            $draft->publish_status,
            $draft->publish_status,
            'Original review opened for manual reply workflow.',
            $user,
            [
                'has_original_review_url' => $draft->review !== null && $this->reviewOriginalUrlService->hasSafeUrl($draft->review),
                'method' => 'manual',
            ],
        );
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeDraftUser(ReviewReplyDraft $draft, User $user): void
    {
        $draft->loadMissing('tenant');

        if ($draft->tenant === null || ! $user->canAccessTenant($draft->tenant)) {
            throw new AuthorizationException('You are not authorized to manage this manual review reply workflow.');
        }
    }

    private function assertPublishable(ReviewReplyDraft $draft, bool $force): void
    {
        if (in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)) {
            throw new InvalidArgumentException('Rejected or archived drafts cannot be marked manually published.');
        }

        if (trim((string) $draft->draft_text) === '') {
            throw new InvalidArgumentException('Draft text is required before marking manually published.');
        }

        if (! $force && $draft->status !== ReviewReplyDraftStatus::APPROVED && $draft->publish_status !== ReviewReplyPublishStatus::READY_TO_PUBLISH) {
            throw new InvalidArgumentException('Draft must be approved or ready to publish before marking manually published.');
        }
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
