<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyApprovalStatus;
use App\Constants\ReviewReplyAutomationMode;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\LocationSocialDestination;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyApproval;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\ReviewReplyApprovalEligibilityService;
use App\Services\Greplio\ReviewReplyApprovalService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class ReviewReplyApprovalWorkflowTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
    }

    public function test_approval_mode_is_available_and_default_remains_manual(): void
    {
        $this->assertSame(ReviewReplyAutomationMode::MANUAL_ONLY, app(LocationMonitoringSetting::class)->getAttribute('review_reply_mode'));
        $this->assertContains(ReviewReplyAutomationMode::APPROVAL_REQUIRED, array_keys(ReviewReplyAutomationMode::OPTIONS));

        $setting = LocationMonitoringSetting::factory()->create();

        $this->assertSame([1, 2, 3, 4, 5], $setting->approval_required_ratings);
        $this->assertSame([1, 2, 3, 4, 5], $setting->magic_link_ratings);
    }

    public function test_approval_eligibility_accepts_four_and_five_star_reviews(): void
    {
        foreach ([4, 5] as $rating) {
            $context = $this->createEligibleReview($rating, ReviewReplyAutomationMode::APPROVAL_REQUIRED);

            $this->assertTrue(app(ReviewReplyApprovalEligibilityService::class)->evaluate($context['review'])['eligible']);
        }
    }

    public function test_approval_eligibility_accepts_all_configured_stars_but_rejects_risk_reportable_and_unmapped_reviews(): void
    {
        foreach ([1, 2, 3] as $rating) {
            $context = $this->createEligibleReview($rating, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
            $this->assertTrue(app(ReviewReplyApprovalEligibilityService::class)->evaluate($context['review'])['eligible']);
        }

        $risk = $this->createEligibleReview(5, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $risk['review']->tenant_id,
            'location_id' => $risk['review']->location_id,
            'review_id' => $risk['review']->id,
            'status' => 'open',
        ]);
        $this->assertFalse(app(ReviewReplyApprovalEligibilityService::class)->evaluate($risk['review'])['eligible']);

        $reportable = $this->createEligibleReview(5, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $reportable['review']->tenant_id,
            'location_id' => $reportable['review']->location_id,
            'review_id' => $reportable['review']->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
        ]);
        $this->assertFalse(app(ReviewReplyApprovalEligibilityService::class)->evaluate($reportable['review'])['eligible']);

        $unmapped = $this->createEligibleReview(5, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
        ReviewProviderMapping::query()->where('greplio_review_id', $unmapped['review']->id)->delete();
        $this->assertFalse(app(ReviewReplyApprovalEligibilityService::class)->evaluate($unmapped['review'])['eligible']);
    }

    public function test_magic_link_all_stars_are_allowed_for_approval(): void
    {
        foreach ([1, 2, 3, 4, 5] as $rating) {
            $context = $this->createEligibleReview($rating, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
            $eligibility = app(ReviewReplyApprovalEligibilityService::class)->evaluate($context['review']);

            $this->assertTrue($eligibility['eligible']);
            $this->assertTrue($eligibility['magic_link_allowed']);
        }
    }

    public function test_approval_service_creates_pending_approval_and_task_once(): void
    {
        $context = $this->createEligibleReview(5, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
        Http::preventStrayRequests();
        Http::fake();

        $service = app(ReviewReplyApprovalService::class);
        $first = $service->createPendingApproval($context['review']);
        $second = $service->createPendingApproval($context['review']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(ReviewReplyApprovalStatus::PENDING, $first->status);
        $this->assertSame(1, ReviewReplyApproval::query()->where('review_id', $context['review']->id)->count());
        $this->assertSame(1, ReputationTask::query()->where('source_key', 'approval-'.$first->id)->count());
        $this->assertSame(ReputationTaskType::APPROVE_REPLY_DRAFTS, ReputationTask::query()->where('source_key', 'approval-'.$first->id)->value('task_type'));
        Http::assertNothingSent();
    }

    public function test_approve_and_publish_posts_through_bundle_and_marks_approval_published(): void
    {
        $context = $this->createEligibleReview(5, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
        $approval = app(ReviewReplyApprovalService::class)->createPendingApproval($context['review']);
        $bundleReviewId = $context['mapping']->provider_review_id;
        $replyText = $context['draft']->draft_text;
        $noReply = $this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE');
        $withReply = $this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE', $replyText);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$bundleReviewId.'*' => Http::sequence()
                ->push($noReply, 200)
                ->push($withReply, 200)
                ->push($withReply, 200),
        ]);
        Mail::fake();

        $result = app(ReviewReplyApprovalService::class)->approveAndPublish($approval, null, $replyText);

        $this->assertTrue($result['reply_verified']);
        $this->assertSame(ReviewReplyApprovalStatus::PUBLISHED, $approval->refresh()->status);
        $this->assertSame(true, (bool) $context['review']->refresh()->has_owner_answer);
        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $context['draft']->refresh()->publish_status);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'googleapis.com') || str_contains($request->url(), 'mybusiness'));
        Mail::assertNothingSent();
    }

    public function test_reject_does_not_publish_and_marks_rejected(): void
    {
        $context = $this->createEligibleReview(5, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
        $approval = app(ReviewReplyApprovalService::class)->createPendingApproval($context['review']);
        Http::preventStrayRequests();
        Http::fake();

        app(ReviewReplyApprovalService::class)->reject($approval);

        $this->assertSame(ReviewReplyApprovalStatus::REJECTED, $approval->refresh()->status);
        $this->assertSame(false, (bool) $context['review']->refresh()->has_owner_answer);
        Http::assertNothingSent();
    }

    public function test_magic_url_is_signed_and_expiring(): void
    {
        $context = $this->createEligibleReview(5, ReviewReplyAutomationMode::APPROVAL_REQUIRED);
        $approval = app(ReviewReplyApprovalService::class)->createPendingApproval($context['review']);

        $url = app(ReviewReplyApprovalService::class)->magicUrl($approval);

        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);
    }

    /**
     * @return array<string, mixed>
     */
    private function createEligibleReview(int $rating, string $mode): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Approval Location',
        ]);
        LocationMonitoringSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_mode' => $mode,
        ]);
        $teamId = 'team_'.fake()->unique()->uuid();
        $accountId = 'sa_'.fake()->unique()->uuid();
        $channelId = 'accounts/113955601912219533478/locations/'.(5000000 + $location->id);
        $this->createBinding($location, $teamId, $accountId, $channelId);

        $externalReviewId = 'accounts/113955601912219533478/locations/5052982974503891187/reviews/'.fake()->uuid();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_review_id' => $externalReviewId,
            'reviewer_name' => 'Approval Reviewer',
            'review_text' => 'Great experience.',
            'rating' => $rating,
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);
        $draft = ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'draft_text' => 'Thank you for your kind review. We appreciate your feedback and hope to see you again.',
            'status' => ReviewReplyDraftStatus::APPROVED,
            'publish_status' => ReviewReplyPublishStatus::READY_TO_PUBLISH,
        ]);
        $mapping = ReviewProviderMapping::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'greplio_review_id' => $review->id,
            'provider' => 'bundlesocial',
            'provider_team_id' => $teamId,
            'provider_social_account_id' => $accountId,
            'provider_review_id' => 'bundle_review_'.fake()->uuid(),
            'external_review_id' => $externalReviewId,
            'external_destination_id' => $channelId,
            'verification_method' => 'EXACT',
            'verified_at' => now(),
            'status' => 'eligible',
            'metadata' => ['source' => 'test'],
        ]);

        return [
            'tenant' => $tenant,
            'location' => $location,
            'review' => $review,
            'draft' => $draft,
            'mapping' => $mapping,
        ];
    }

    private function createBinding(Location $location, string $teamId, string $accountId, string $channelId): void
    {
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio - '.$location->name,
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => $accountId,
            'selected_channel_id' => $channelId,
            'status' => SocialConnectionStatus::CONNECTED,
            'last_reconciled_at' => now(),
        ]);
        $destination = SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
            'external_destination_id' => $channelId,
            'name' => $location->name,
            'address' => 'Test address',
            'destination_identity_hash' => hash('sha256', $channelId),
            'status' => 'discovered',
            'last_seen_at' => now(),
        ]);
        LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bundleReview(string $id, string $externalReviewId, string $starRating, ?string $replyComment = null): array
    {
        return [
            'id' => $id,
            'externalReviewId' => $externalReviewId,
            'starRating' => $starRating,
            'reviewReplyComment' => $replyComment,
        ];
    }
}
