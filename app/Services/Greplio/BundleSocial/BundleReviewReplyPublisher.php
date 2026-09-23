<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\SocialWorkspaceRole;
use App\Constants\TenancyPermissionConstants;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\ReviewRiskAlert;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Demo\GreplioDemoGuardService;
use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use App\Services\Greplio\ReputationTaskService;
use App\Services\TenantPermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BundleReviewReplyPublisher
{
    public function __construct(
        private readonly BundleGoogleBusinessConnectionService $connectionService,
        private readonly BundleGoogleReviewClient $reviewClient,
        private readonly TenantPermissionService $tenantPermissionService,
        private readonly LocationAccessService $locationAccessService,
    ) {}

    /**
     * @return array{review_id: int, bundle_review_id: string, reply_text: string, reply_verified: bool}
     *
     * @throws AuthorizationException
     * @throws BundleSocialClientException
     * @throws InvalidArgumentException
     * @throws SocialRoutingException
     */
    public function publish(Review $review, User $user, Tenant $tenant, ?string $replyText = null): array
    {
        app(GreplioExternalWriteGate::class)
            ->assertOpen((int) $tenant->id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REPLY, $review);

        app(GreplioDemoGuardService::class)
            ->assertNotDemo($tenant, 'review reply publish');

        $this->authorize($review, $user, $tenant);

        return $this->publishNow($review, $tenant, $replyText, $user);
    }

    /**
     * @throws AuthorizationException
     * @throws BundleSocialClientException
     * @throws InvalidArgumentException
     * @throws SocialRoutingException
     */
    public function publishAutomation(Review $review, Tenant $tenant, string $replyText): array
    {
        app(GreplioExternalWriteGate::class)
            ->assertOpen((int) $tenant->id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REPLY, $review);

        app(GreplioDemoGuardService::class)
            ->assertNotDemo($tenant, 'review reply publish automation');

        if ((int) $review->tenant_id !== (int) $tenant->id) {
            throw new AuthorizationException('This review does not belong to the current workspace.');
        }

        return $this->publishNow($review, $tenant, $replyText, null);
    }

    /**
     * @throws BundleSocialClientException
     * @throws InvalidArgumentException
     * @throws SocialRoutingException
     */
    private function publishNow(Review $review, Tenant $tenant, ?string $replyText, ?User $user): array
    {
        $review->loadMissing(['location', 'latestReportabilityAnalysis', 'riskAlerts']);
        $draft = $this->latestDraft($review);

        if ($draft === null || blank($draft->draft_text)) {
            throw new InvalidArgumentException('No suggested reply is available for this review.');
        }

        if ($this->isAlreadyPublished($review, $draft)) {
            throw new InvalidArgumentException('This review is already published or already has an owner reply.');
        }

        if (in_array($draft->status, [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED], true)) {
            throw new InvalidArgumentException('This suggested reply is rejected or archived.');
        }

        $this->assertSafeReview($review);

        $connection = $this->connectionService->forLocation($review->location);

        if (! $connection['connected']) {
            throw new SocialRoutingException('Connect Google Business for this location before posting replies.');
        }

        $bundleReview = $this->resolveBundleReview($review, $connection);

        if (filled($bundleReview['reviewReplyComment'] ?? null)) {
            throw new InvalidArgumentException('This review already has an owner reply.');
        }

        $replyText = $replyText ?? (string) $draft->draft_text;
        $bundleReviewId = (string) $bundleReview['id'];
        $teamId = (string) $connection['team_id'];

        $result = $this->reviewClient->reply($bundleReviewId, [
            'teamId' => $teamId,
            'comment' => $replyText,
        ]);
        $verified = $this->reviewClient->review($bundleReviewId, $teamId);

        if (! filled($verified['reviewReplyComment'] ?? null)) {
            throw new BundleSocialClientException('Bundle.social did not return a verified owner reply after the reply request.');
        }

        DB::transaction(function () use ($review, $draft, $user, $replyText, $bundleReviewId, $result): void {
            $fromStatus = $draft->publish_status ?: ReviewReplyPublishStatus::NOT_READY;

            $draft->update([
                'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
                'published_at' => now(),
                'published_by' => $user?->id,
                'external_publish_reference' => $bundleReviewId,
                'publish_blocked_reason' => null,
                'publish_metadata' => [
                    'method' => 'bundle_social',
                    'bundle_review_id' => $bundleReviewId,
                    'reply_text' => $replyText,
                    'provider_response' => $this->sanitizedResponse($result),
                ],
            ]);

            $review->update([
                'owner_reply_text' => $replyText,
                'owner_answer' => $replyText,
                'owner_answered_at' => now(),
                'has_owner_answer' => true,
                'is_answered' => true,
            ]);

            ReviewReplyDraftEvent::query()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_reply_draft_id' => $draft->id,
                'review_id' => $review->id,
                'user_id' => $user?->id,
                'event_type' => ReviewReplyDraftEventType::MANUALLY_PUBLISHED,
                'from_status' => $fromStatus,
                'to_status' => ReviewReplyPublishStatus::PUBLISHED,
                'message' => 'Reply posted to Google through Bundle.social.',
                'metadata' => [
                    'method' => 'bundle_social',
                    'bundle_review_id' => $bundleReviewId,
                ],
            ]);
        });

        /* Step 37B — the assigned staff task follows the canonical item. */
        $tenant = $review->tenant ?? Tenant::query()->find($review->tenant_id);

        if ($tenant !== null) {
            app(ReputationTaskService::class)->closeTasksForSettledSource(
                $tenant,
                'review_reply_draft',
                'review-reply-draft:'.$draft->id,
                'The reply was published to Google.',
            );
        }

        return [
            'review_id' => $review->id,
            'bundle_review_id' => $bundleReviewId,
            'reply_text' => $replyText,
            'reply_verified' => true,
        ];
    }

    private function authorize(Review $review, User $user, Tenant $tenant): void
    {
        if ((int) $review->tenant_id !== (int) $tenant->id || ! $user->canAccessTenant($tenant)) {
            throw new AuthorizationException('This review does not belong to the current workspace.');
        }

        if (! $this->tenantPermissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        )) {
            throw new AuthorizationException('You do not have permission to post review replies.');
        }

        if (! $this->locationAccessService->canAccessLocation($user, $tenant, $review->location_id)) {
            throw new AuthorizationException('You do not have access to this review location.');
        }
    }

    private function latestDraft(Review $review): ?ReviewReplyDraft
    {
        if ($review->relationLoaded('replyDrafts')) {
            return $review->replyDrafts->sortByDesc('id')->first();
        }

        return $review->replyDrafts()->latest('id')->first();
    }

    private function isAlreadyPublished(Review $review, ReviewReplyDraft $draft): bool
    {
        return $draft->publish_status === ReviewReplyPublishStatus::PUBLISHED
            || $review->is_answered
            || $review->has_owner_answer
            || filled($review->owner_answer)
            || filled($review->owner_reply_text);
    }

    private function assertSafeReview(Review $review): void
    {
        $riskAlert = ReviewRiskAlert::query()
            ->where('review_id', $review->id)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->exists();

        if ($riskAlert) {
            throw new InvalidArgumentException('This review has an open risk alert and cannot be posted from this action.');
        }

        $reportableStatus = $review->latestReportabilityAnalysis?->status;
        $blockedReportableStatus = in_array($reportableStatus, [
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
        ], true);

        if ($blockedReportableStatus) {
            throw new InvalidArgumentException('This review has a reportability flag and cannot be posted from this action.');
        }
    }

    /**
     * @param  array{connected: bool, team_id: ?string, account_id: ?string, channel_id: ?string, reason: ?string}  $connection
     * @return array<string, mixed>
     */
    private function resolveBundleReview(Review $review, array $connection): array
    {
        $teamId = (string) $connection['team_id'];
        $existing = ReviewProviderMapping::query()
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
            ->first();

        if ($existing !== null) {
            return $this->reviewClient->review((string) $existing->provider_review_id, $teamId);
        }

        $page = $this->reviewClient->reviews([
            'teamId' => $teamId,
            'limit' => 100,
            'offset' => 0,
        ]);

        $matches = collect($page['reviews'] ?? [])
            ->filter(fn (mixed $item): bool => is_array($item)
                && (string) ($item['externalReviewId'] ?? '') === (string) $review->external_review_id)
            ->values();

        if ($matches->count() === 0) {
            throw new SocialRoutingException('Could not match this review in Bundle. Import/reconcile reviews first.');
        }

        if ($matches->count() > 1) {
            throw new SocialRoutingException('Could not uniquely match this review in Bundle.');
        }

        $bundleReview = $matches->first();
        $this->persistMapping($review, $connection, $bundleReview);

        return $bundleReview;
    }

    /**
     * @param  array{connected: bool, team_id: ?string, account_id: ?string, channel_id: ?string, reason: ?string}  $connection
     * @param  array<string, mixed>  $bundleReview
     */
    private function persistMapping(Review $review, array $connection, array $bundleReview): void
    {
        $workspace = SocialWorkspace::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->where('provider_slug', 'bundle_social')
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->where('external_team_id', $connection['team_id'])
            ->first();

        $providerWorkspaceId = $workspace?->id;

        ReviewProviderMapping::query()->updateOrCreate(
            [
                'provider' => 'bundlesocial',
                'provider_team_id' => $connection['team_id'],
                'provider_review_id' => $bundleReview['id'] ?? null,
            ],
            [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'greplio_review_id' => $review->id,
                'provider_workspace_id' => $providerWorkspaceId,
                'provider_social_account_id' => $bundleReview['socialAccountId'] ?? $connection['account_id'],
                'external_review_id' => $bundleReview['externalReviewId'] ?? $review->external_review_id,
                'external_destination_id' => $connection['channel_id'],
                'verification_method' => 'EXACT',
                'verified_at' => now(),
                'status' => 'eligible',
                'metadata' => array_merge($bundleReview, [
                    'source' => 'bundle_manual_reply_publisher',
                ]),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function sanitizedResponse(array $response): array
    {
        return [
            'id' => $response['id'] ?? null,
            'team_id' => $response['teamId'] ?? null,
            'external_review_id' => $response['externalReviewId'] ?? null,
            'review_reply_comment' => $response['reviewReplyComment'] ?? null,
            'review_reply_updated_at' => $response['reviewReplyUpdatedAt'] ?? null,
        ];
    }
}
