<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyApprovalStatus;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyApproval;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\BundleSocial\SocialAuditLogger;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ReviewReplyApprovalService
{
    public function __construct(
        private readonly ReviewReplyApprovalEligibilityService $eligibilityService,
        private readonly BundleReviewReplyPublisher $publisher,
        private readonly SocialAuditLogger $auditLogger,
    ) {}

    public function createPendingApproval(Review $review, ?User $requestedBy = null): ReviewReplyApproval
    {
        $eligibility = $this->eligibilityService->evaluate($review);

        if (! $eligibility['eligible']) {
            throw new InvalidArgumentException(implode(' ', $eligibility['reasons']));
        }

        $existing = ReviewReplyApproval::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->where('status', ReviewReplyApprovalStatus::PENDING)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $mapping = ReviewProviderMapping::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->where('provider', 'bundlesocial')
            ->where('status', 'eligible')
            ->whereNotNull('provider_review_id')
            ->where(function ($query) use ($review): void {
                $query
                    ->where('greplio_review_id', $review->id)
                    ->orWhere('external_review_id', $review->external_review_id);
            })
            ->firstOrFail();

        $draft = $review->replyDrafts()->latest('id')->first();

        $approval = ReviewReplyApproval::query()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'review_reply_draft_id' => $draft?->id,
            'requested_by_user_id' => $requestedBy?->id,
            'status' => ReviewReplyApprovalStatus::PENDING,
            'mode' => 'approval_required',
            'suggested_reply_text' => (string) $draft?->draft_text,
            'final_reply_text' => (string) $draft?->draft_text,
            'bundle_team_id' => $mapping->provider_team_id,
            'bundle_review_id' => $mapping->provider_review_id,
            'expires_at' => now()->addHours(72),
            'metadata' => [
                'source' => 'review_reply_approval_scan',
                'magic_link_allowed' => (bool) ($eligibility['magic_link_allowed'] ?? false),
            ],
        ]);

        $this->auditLogger->record(
            Tenant::query()->findOrFail($review->tenant_id),
            'review_reply_approval_created',
            $requestedBy,
            $approval,
            [
                'review_id' => $review->id,
                'location_id' => $review->location_id,
                'bundle_review_id' => $mapping->provider_review_id,
            ],
        );

        ReputationTask::query()->firstOrCreate(
            [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'source' => 'review_reply_approval',
                'source_key' => 'approval-'.$approval->id,
            ],
            [
                'task_type' => ReputationTaskType::APPROVE_REPLY_DRAFTS,
                'status' => 'open',
                'title' => 'Approve Google review reply',
                'description' => 'Review and approve this suggested Google review reply before Greplio posts it through Bundle.social.',
                'due_at' => now()->addHours(72),
                'metadata' => [
                    'review_reply_approval_id' => $approval->id,
                    'magic_url' => $this->magicUrl($approval),
                ],
            ],
        );

        return $approval;
    }

    /**
     * @return array<string, mixed>
     */
    public function approveAndPublish(ReviewReplyApproval $approval, ?User $actor = null, ?string $finalReplyText = null): array
    {
        $this->assertPendingAndNotExpired($approval);
        $this->assertActorScope($approval, $actor);

        $finalReplyText = Str::squish($finalReplyText ?? $approval->final_reply_text ?? $approval->suggested_reply_text);

        if (blank($finalReplyText) || Str::length($finalReplyText) < 20 || preg_match('/https?:\/\/|www\./i', $finalReplyText) === 1) {
            throw new InvalidArgumentException('Final reply text is empty, too short, or unsafe.');
        }

        $approval->loadMissing(['review.location', 'draft']);

        if ($approval->review->is_answered
            || $approval->review->has_owner_answer
            || filled($approval->review->owner_answer)
            || filled($approval->review->owner_reply_text)) {
            throw new InvalidArgumentException('This review already has an owner reply.');
        }

        $tenant = Tenant::query()->findOrFail($approval->tenant_id);

        try {
            $result = $this->publisher->publishAutomation($approval->review, $tenant, $finalReplyText);
        } catch (\Throwable $exception) {
            $approval->update([
                'status' => ReviewReplyApprovalStatus::FAILED,
                'failure_reason' => $exception->getMessage(),
            ]);

            $this->auditLogger->record(
                $tenant,
                'review_reply_approval_publish_failed',
                $actor,
                $approval,
                [
                    'reason' => $exception->getMessage(),
                ],
            );

            throw $exception;
        }

        $approval->update([
            'status' => ReviewReplyApprovalStatus::PUBLISHED,
            'approved_by_user_id' => $actor?->id,
            'approved_at' => now(),
            'published_at' => now(),
            'final_reply_text' => $finalReplyText,
            'bundle_response_id' => $result['bundle_review_id'] ?? null,
            'failure_reason' => null,
        ]);

        $this->auditLogger->record(
            $tenant,
            'review_reply_approval_published',
            $actor,
            $approval,
            [
                'bundle_review_id' => $result['bundle_review_id'] ?? null,
            ],
        );

        return $result;
    }

    public function reject(ReviewReplyApproval $approval, ?User $actor = null, string $reason = ''): ReviewReplyApproval
    {
        $this->assertPendingAndNotExpired($approval);
        $this->assertActorScope($approval, $actor);

        $approval->update([
            'status' => ReviewReplyApprovalStatus::REJECTED,
            'rejected_by_user_id' => $actor?->id,
            'rejected_at' => now(),
            'failure_reason' => $reason ?: null,
        ]);

        $this->auditLogger->record(
            Tenant::query()->findOrFail($approval->tenant_id),
            'review_reply_approval_rejected',
            $actor,
            $approval,
            ['reason' => $reason],
        );

        return $approval;
    }

    public function editFinalReply(ReviewReplyApproval $approval, string $finalReplyText, ?User $actor = null): ReviewReplyApproval
    {
        $this->assertPendingAndNotExpired($approval);
        $this->assertActorScope($approval, $actor);

        if (blank($finalReplyText) || Str::length(Str::squish($finalReplyText)) < 20 || preg_match('/https?:\/\/|www\./i', $finalReplyText) === 1) {
            throw new InvalidArgumentException('Final reply text is empty, too short, or unsafe.');
        }

        $approval->update(['final_reply_text' => Str::squish($finalReplyText)]);

        return $approval;
    }

    public function magicUrl(ReviewReplyApproval $approval): string
    {
        return URL::temporarySignedRoute(
            'review-reply-approvals.magic',
            now()->addHours(72),
            [
                'approval' => $approval->id,
            ],
        );
    }

    private function assertPendingAndNotExpired(ReviewReplyApproval $approval): void
    {
        if ($approval->status !== ReviewReplyApprovalStatus::PENDING) {
            throw new InvalidArgumentException('This approval is no longer pending.');
        }

        if ($approval->expires_at !== null && Carbon::parse($approval->expires_at)->isPast()) {
            throw new InvalidArgumentException('This approval link has expired.');
        }
    }

    private function assertActorScope(ReviewReplyApproval $approval, ?User $actor): void
    {
        if ($actor === null) {
            return;
        }

        $tenant = Tenant::query()->findOrFail($approval->tenant_id);

        if (! $actor->canAccessTenant($tenant)) {
            throw new AuthorizationException('You do not have access to this approval.');
        }
    }
}
