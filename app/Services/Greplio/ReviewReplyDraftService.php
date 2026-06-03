<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

class ReviewReplyDraftService
{
    public function __construct(
        private BrandVoiceSettingsService $brandVoiceSettingsService
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function createDraftForReview(Review $review, array $options = []): ?ReviewReplyDraft
    {
        if ($review->is_answered || filled($review->owner_reply_text)) {
            return null;
        }

        $status = $review->is_risky
            ? ReviewReplyDraftStatus::NEEDS_APPROVAL
            : ReviewReplyDraftStatus::DRAFT;

        return ReviewReplyDraft::query()->firstOrCreate([
            'tenant_id' => $review->tenant_id,
            'review_id' => $review->id,
        ], [
            'location_id' => $review->location_id,
            'status' => $status,
            'draft_text' => $this->generateDraftText($review, $options),
            'generator_slug' => 'local-deterministic',
            'metadata' => [
                'brand_voice' => $this->brandVoice($options),
                'is_risky' => $review->is_risky,
            ],
        ]);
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
            'status' => ReviewReplyDraftStatus::DRAFT,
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
    private function generateDraftText(Review $review, array $options): string
    {
        $reviewerName = filled($review->reviewer_name) ? $review->reviewer_name : 'there';
        $brandVoice = $this->brandVoice($options);

        $reply = "Hi {$reviewerName}, thank you for taking the time to share your feedback.";

        if ($review->rating >= 4) {
            $reply .= ' We are glad to hear you had a positive experience.';
        } else {
            $reply .= ' We are sorry your experience did not meet expectations, and we would like the opportunity to make it right.';
        }

        if (filled($brandVoice)) {
            $reply .= ' We will keep our response '.$brandVoice.'.';
        }

        return Str::limit($reply, 1000, '');
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function brandVoice(array $options): ?string
    {
        $brandVoice = $options['brand_voice'] ?? $options['brand_voice_summary'] ?? null;

        if (filled($brandVoice)) {
            return (string) $brandVoice;
        }

        $tenant = $options['tenant'] ?? null;

        if ($tenant instanceof Tenant) {
            return $this->brandVoiceSettingsService->summaryForTenant($tenant);
        }

        return null;
    }
}
