<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\CustomerIssue;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use App\Services\Greplio\ReviewReplyDraftService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;

class ReviewsAiRepliesPhase1Test extends FeatureTest
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('app.teams_enabled', false);
        config()->set('services.greplio.reply_draft_provider', 'rule_based');
    }

    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }

    private function review(array $attributes = []): Review
    {
        return Review::factory()->create(array_merge([
            'is_answered' => false,
            'has_owner_answer' => false,
            'owner_answer' => null,
            'owner_reply_text' => null,
        ], $attributes));
    }

    // ── Tenant / location scoping ────────────────────────────

    public function test_reviews_table_query_is_tenant_scoped(): void
    {
        [$tenantA] = $this->actor();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $reviewA = $this->review(['tenant_id' => $tenantA->id, 'location_id' => $locationA->id]);
        $reviewB = $this->review(['tenant_id' => $tenantB->id, 'location_id' => $locationB->id]);

        $ids = ReviewResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($reviewA->id, $ids);
        $this->assertNotContains($reviewB->id, $ids);
    }

    public function test_reviews_table_query_is_location_permission_scoped(): void
    {
        $tenant = $this->createTenant();
        $visible = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
            'user_id' => $user->id,
            'assignment_role' => 'location_manager',
        ]);
        $visibleReview = $this->review(['tenant_id' => $tenant->id, 'location_id' => $visible->id]);
        $hiddenReview = $this->review(['tenant_id' => $tenant->id, 'location_id' => $hidden->id]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $ids = ReviewResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($visibleReview->id, $ids);
        $this->assertNotContains($hiddenReview->id, $ids);
    }

    // ── Customer states ──────────────────────────────────────

    public function test_customer_state_classification_is_simple(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $needsReply = $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $needsReply->id,
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);

        $ready = $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $ready->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => 'Draft reply.',
        ]);

        $published = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thanks.',
        ]);

        $blocked = $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $blocked->id,
            'status' => ReviewReplyDraftStatus::REJECTED,
            'draft_text' => 'Rejected draft.',
        ]);

        $notNeeded = $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $notNeeded->id,
            'reply_needed' => false,
            'analyzed_at' => now(),
        ]);

        $this->assertSame('needs_reply', ReviewResource::customerState($needsReply));
        $this->assertSame('ready', ReviewResource::customerState($ready));
        $this->assertSame('published', ReviewResource::customerState($published));
        $this->assertSame('blocked', ReviewResource::customerState($blocked));
        $this->assertSame('not_needed', ReviewResource::customerState($notNeeded));
    }

    public function test_owner_reply_detection_marks_published(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_reply_text' => 'Imported owner reply.',
        ]);
        $review->setRelation('latestOpenRiskAlert', null);

        $this->assertSame('published', ReviewResource::customerState($review));
        $this->assertSame('Answered', ReviewResource::replyStatusLabel($review));
        $this->assertSame('View reply', ReviewResource::primaryActionLabel($review));
    }

    // ── AI reply flow ────────────────────────────────────────

    public function test_generate_reply_action_creates_draft(): void
    {
        Http::fake();
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_text' => 'Great service and friendly staff.',
            'rating' => 5,
        ]);

        Livewire::test(ListReviews::class)
            ->callTableAction('generateReply', $review)
            ->assertNotified();

        $this->assertDatabaseHas('review_reply_drafts', [
            'review_id' => $review->id,
        ]);
    }

    public function test_generate_reply_failure_is_customer_safe(): void
    {
        Http::fake();
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $this->app->instance(ReviewReplyDraftService::class, Mockery::mock(ReviewReplyDraftService::class, function ($mock): void {
            $mock->shouldReceive('createDraftForReview')->andThrow(new \RuntimeException('provider boom'));
        }));

        Livewire::test(ListReviews::class)
            ->callTableAction('generateReply', $review)
            ->assertNotified();

        $this->assertDatabaseMissing('review_reply_drafts', [
            'review_id' => $review->id,
        ]);
    }

    // ── Risk / reportable handoff ────────────────────────────

    public function test_risk_alert_review_shows_review_issue_handoff(): void
    {
        Http::fake();
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
        ]);
        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->assertSame('blocked', ReviewResource::customerState($review->refresh()));
        $this->assertSame('Review issue', ReviewResource::primaryActionLabel($review->refresh()));

        /*
         * Step 26B.1 — Customer Issues own the workflow, so the legacy Risk
         * Alert hand-off is hidden until the review actually produced a
         * Customer Issue. Create that canonical issue and assert the hand-off.
         */
        CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
        ]);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('reviewIssue', $review->refresh())
            ->assertTableActionVisible('openRiskAlert', $review->refresh());
    }

    public function test_reportable_review_shows_reportability_handoff(): void
    {
        Http::fake();
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
        ]);

        $this->assertSame('blocked', ReviewResource::customerState($review->refresh()));

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('reviewIssue', $review->refresh())
            ->assertTableActionVisible('openReportability', $review->refresh());
    }

    // ── One primary action per state ─────────────────────────

    public function test_one_primary_action_per_customer_state(): void
    {
        Http::fake();
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $needsReply = $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $needsReply->id,
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);

        $ready = $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $ready->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => 'Draft reply.',
        ]);

        $published = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thanks.',
        ]);

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->assertTableActionVisible('generateReply', $needsReply)
            ->assertTableActionHidden('reviewIssue', $needsReply)
            ->assertTableActionHidden('generateReply', $ready)
            ->assertTableActionVisible('readAndReply', $ready)
            ->assertTableActionHidden('generateReply', $published)
            ->assertTableActionVisible('readAndReply', $published);
    }

    // ── Publish safety ───────────────────────────────────────

    public function test_publish_guard_requires_suggested_reply(): void
    {
        $context = $this->connectedContext(withDraft: false);
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No suggested reply');

        app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $context['user'],
            $context['tenant'],
        );
    }

    public function test_publish_prevents_duplicate_when_already_published(): void
    {
        $context = $this->connectedContext();
        $context['draft']->update(['publish_status' => ReviewReplyPublishStatus::PUBLISHED]);
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already published');

        app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $context['user'],
            $context['tenant'],
        );
    }

    public function test_publish_requires_verified_gbp_destination(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => 'Draft reply.',
        ]);
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(SocialRoutingException::class);

        app(BundleReviewReplyPublisher::class)->publish($review, $user, $tenant);
    }

    public function test_already_replied_review_is_not_published_again(): void
    {
        $context = $this->connectedContext();
        $context['review']->update([
            'owner_answer' => 'Existing owner reply.',
            'has_owner_answer' => true,
            'is_answered' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already published');

        app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $context['user'],
            $context['tenant'],
        );
    }

    public function test_provider_failure_is_customer_safe_and_not_marked_published(): void
    {
        $context = $this->connectedContext();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$context['bundle_review_id'].'*' => Http::response(['error' => 'boom'], 500),
        ]);

        try {
            app(BundleReviewReplyPublisher::class)->publish(
                $context['review'],
                $context['user'],
                $context['tenant'],
            );
            $this->fail('Expected publish to fail.');
        } catch (BundleSocialClientException) {
            // Expected.
        }

        $this->assertNotSame(ReviewReplyPublishStatus::PUBLISHED, $context['draft']->refresh()->publish_status);
        $this->assertFalse($context['review']->refresh()->is_answered);
        $this->assertNull($context['review']->refresh()->owner_answer);
    }

    public function test_no_real_provider_write_during_page_rendering(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->review(['tenant_id' => $tenant->id, 'location_id' => $location->id]);

        Http::preventStrayRequests();

        Livewire::test(ListReviews::class)->assertOk();
    }

    // ── Helpers ──────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function connectedContext(bool $withDraft = true): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dental Clinic Demo Postify',
        ]);
        $teamId = 'team_'.fake()->unique()->uuid();
        $accountId = 'sa_'.fake()->unique()->uuid();
        $channelId = 'accounts/113955601912219533478/locations/'.(5000000 + $location->id);

        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio - Dental Clinic Demo Postify',
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => $accountId,
            'selected_channel_id' => $channelId,
            'status' => SocialConnectionStatus::CONNECTED,
            'last_reconciled_at' => now(),
        ]);
        $destination = SocialDestination::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
            'external_destination_id' => $channelId,
            'name' => 'Dental Clinic Demo Postify',
            'address' => 'neculau nr 2, iasi 700522, RO',
            'destination_identity_hash' => hash('sha256', $channelId),
            'status' => 'discovered',
            'last_seen_at' => now(),
        ]);
        LocationSocialDestination::query()->create([
            'tenant_id' => $tenant->id,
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

        $externalReviewId = 'accounts/113955601912219533478/locations/5052982974503891187/reviews/'.fake()->uuid();
        $review = $this->review([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_review_id' => $externalReviewId,
            'reviewer_name' => 'Demo Reviewer',
            'review_text' => 'Great demo experience.',
            'rating' => 5,
        ]);
        $draft = $withDraft
            ? ReviewReplyDraft::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'draft_text' => 'Thank you for your kind review. We appreciate you taking the time to share your experience.',
                'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            ])
            : null;

        $bundleReviewId = 'bundle_review_'.fake()->uuid();
        ReviewProviderMapping::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'greplio_review_id' => $review->id,
            'provider_workspace_id' => $workspace->id,
            'provider' => 'bundlesocial',
            'provider_team_id' => $teamId,
            'provider_social_account_id' => $accountId,
            'provider_review_id' => $bundleReviewId,
            'external_review_id' => $externalReviewId,
            'external_destination_id' => $channelId,
            'verification_method' => 'EXACT',
            'verified_at' => now(),
            'status' => 'eligible',
            'metadata' => ['source' => 'test'],
        ]);

        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews*' => Http::response([
                'id' => $bundleReviewId,
                'socialAccountId' => 'sa_demo',
                'teamId' => $teamId,
                'externalReviewId' => $externalReviewId,
                'reviewerDisplayName' => 'Demo Reviewer',
                'starRating' => '5',
                'comment' => 'Great demo experience.',
                'reviewReplyComment' => null,
            ]),
        ]);

        return [
            'tenant' => $tenant,
            'user' => $user,
            'location' => $location,
            'review' => $review,
            'draft' => $draft,
            'bundle_review_id' => $bundleReviewId,
        ];
    }
}
