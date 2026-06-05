<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;

class ReviewReplyDraftApprovalWorkflowTest extends FeatureTest
{
    public function test_safe_draft_can_be_approved(): void
    {
        Http::preventStrayRequests();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $draft = $this->createDraft($tenant, [
            'status' => ReviewReplyDraftStatus::DRAFT,
        ]);

        $draft = app(ReviewReplyDraftService::class)->approve($draft, $user, $tenant);

        $this->assertSame(ReviewReplyDraftStatus::APPROVED, $draft->status);
        $this->assertSame($user->id, $draft->approved_by_user_id);
        $this->assertNotNull($draft->approved_at);
        $this->assertNull($draft->rejected_by_user_id);
        $this->assertNull($draft->rejected_at);
        $this->assertNull($draft->rejection_reason);
    }

    public function test_needs_approval_draft_can_be_approved(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $draft = $this->createDraft($tenant, [
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        $draft = app(ReviewReplyDraftService::class)->approve($draft, $user, $tenant);

        $this->assertSame(ReviewReplyDraftStatus::APPROVED, $draft->status);
        $this->assertSame($user->id, $draft->approved_by_user_id);
        $this->assertNotNull($draft->approved_at);
    }

    public function test_draft_can_be_rejected_with_reason(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $draft = $this->createDraft($tenant);

        $draft = app(ReviewReplyDraftService::class)->reject($draft, $user, $tenant, 'Needs a softer tone.');

        $this->assertSame(ReviewReplyDraftStatus::REJECTED, $draft->status);
        $this->assertSame($user->id, $draft->rejected_by_user_id);
        $this->assertNotNull($draft->rejected_at);
        $this->assertSame('Needs a softer tone.', $draft->rejection_reason);
        $this->assertNull($draft->approved_by_user_id);
        $this->assertNull($draft->approved_at);
    }

    public function test_rejected_draft_can_be_reset(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $draft = $this->createDraft($tenant, [
            'status' => ReviewReplyDraftStatus::REJECTED,
            'rejected_by_user_id' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => 'Try again.',
        ]);

        $draft = app(ReviewReplyDraftService::class)->resetRejectedToDraft($draft, $user, $tenant);

        $this->assertSame(ReviewReplyDraftStatus::PENDING_REVIEW, $draft->status);
        $this->assertNull($draft->rejected_by_user_id);
        $this->assertNull($draft->rejected_at);
        $this->assertNull($draft->rejection_reason);
    }

    public function test_users_cannot_approve_or_reject_drafts_across_tenants(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA);
        $draft = $this->createDraft($tenantB);
        $service = app(ReviewReplyDraftService::class);

        $this->expectException(AuthorizationException::class);

        $service->approve($draft, $user, $tenantB);
    }

    public function test_users_cannot_reject_drafts_across_tenants(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA);
        $draft = $this->createDraft($tenantB);

        $this->expectException(AuthorizationException::class);

        app(ReviewReplyDraftService::class)->reject($draft, $user, $tenantB, 'No access.');
    }

    public function test_draft_can_be_marked_as_needing_approval(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $draft = $this->createDraft($tenant, [
            'status' => ReviewReplyDraftStatus::DRAFT,
        ]);

        $draft = app(ReviewReplyDraftService::class)->markNeedsApproval($draft, $user, $tenant);

        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
        $this->assertNull($draft->approved_by_user_id);
        $this->assertNull($draft->approved_at);
    }

    public function test_publishing_to_google_is_not_attempted(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $draft = $this->createDraft($tenant);

        app(ReviewReplyDraftService::class)->approve($draft, $user, $tenant);

        Http::assertNothingSent();
    }

    private function createDraft($tenant, array $draftAttributes = []): ReviewReplyDraft
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
        ]);

        return ReviewReplyDraft::factory()->create(array_merge([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::DRAFT,
        ], $draftAttributes));
    }
}
