<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use ReflectionClass;

class BundleReviewReplyManualPostActionTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
    }

    public function test_connection_service_uses_verified_location_specific_mapping(): void
    {
        $context = $this->connectedContext();

        $result = app(BundleGoogleBusinessConnectionService::class)->forLocation($context['location']);

        $this->assertTrue($result['connected']);
        $this->assertSame($context['team_id'], $result['team_id']);
        $this->assertSame($context['account_id'], $result['account_id']);
        $this->assertSame($context['channel_id'], $result['channel_id']);
    }

    public function test_connection_service_does_not_fall_back_to_stale_team(): void
    {
        $location = Location::factory()->create();

        $result = app(BundleGoogleBusinessConnectionService::class)->forLocation($location);

        $this->assertFalse($result['connected']);
        $this->assertNull($result['team_id']);
        $this->assertStringContainsString('No verified primary Google Business destination', (string) $result['reason']);
    }

    public function test_publisher_blocks_when_no_suggested_reply_exists(): void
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

        Http::assertNothingSent();
    }

    public function test_publisher_blocks_when_already_published(): void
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

        Http::assertNothingSent();
    }

    public function test_publisher_blocks_existing_owner_reply(): void
    {
        $context = $this->connectedContext();
        $context['review']->update([
            'owner_reply_text' => 'Existing owner reply.',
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

        Http::assertNothingSent();
    }

    public function test_publisher_blocks_open_risk_alert_and_reportable_review(): void
    {
        $context = $this->connectedContext();
        ReviewRiskAlert::factory()->create([
            'review_id' => $context['review']->id,
            'tenant_id' => $context['tenant']->id,
            'location_id' => $context['location']->id,
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $context['review']->id,
            'tenant_id' => $context['tenant']->id,
            'location_id' => $context['location']->id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ]);
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('open risk alert');

        app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $context['user'],
            $context['tenant'],
        );

        Http::assertNothingSent();
    }

    public function test_publisher_blocks_missing_bundle_review_mapping(): void
    {
        $context = $this->connectedContext(withMapping: false);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews*' => Http::response([
                'reviews' => [],
                'total' => 0,
                'limit' => 100,
                'remainingCapacity' => 100,
            ]),
        ]);

        $this->expectException(SocialRoutingException::class);
        $this->expectExceptionMessage('Could not match this review in Bundle');

        app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $context['user'],
            $context['tenant'],
        );
    }

    public function test_publisher_posts_successfully_and_marks_local_review_published(): void
    {
        $context = $this->connectedContext();
        $reviewId = $context['bundle_review_id'];
        $replyText = $context['draft']->draft_text;
        $noReply = $this->bundleReview($reviewId, $context['review']->external_review_id, 'FIVE');
        $withReply = $this->bundleReview($reviewId, $context['review']->external_review_id, 'FIVE', $replyText);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::sequence()
                ->push($noReply, 200)
                ->push($withReply, 200)
                ->push($withReply, 200),
        ]);
        Mail::fake();

        $result = app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $context['user'],
            $context['tenant'],
        );

        $this->assertTrue($result['reply_verified']);
        $this->assertSame($reviewId, $result['bundle_review_id']);
        $this->assertSame($replyText, $result['reply_text']);

        $this->assertDatabaseHas('review_reply_drafts', [
            'id' => $context['draft']->id,
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'external_publish_reference' => $reviewId,
            'published_by' => $context['user']->id,
        ]);
        $this->assertDatabaseHas('reviews', [
            'id' => $context['review']->id,
            'has_owner_answer' => true,
            'is_answered' => true,
            'owner_reply_text' => $replyText,
        ]);
        $this->assertDatabaseHas('review_reply_draft_events', [
            'review_id' => $context['review']->id,
            'event_type' => ReviewReplyDraftEventType::MANUALLY_PUBLISHED,
            'user_id' => $context['user']->id,
        ]);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/reviews/'.$reviewId.'/reply')
            && $request->method() === 'PUT'
            && $request->data()['teamId'] === $context['team_id']
            && $request->data()['comment'] === $replyText);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
        Mail::assertNothingSent();
    }

    public function test_publisher_failure_does_not_mark_reply_published(): void
    {
        $context = $this->connectedContext();
        $reviewId = $context['bundle_review_id'];
        $noReply = $this->bundleReview($reviewId, $context['review']->external_review_id, 'FIVE');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::sequence()
                ->push($noReply, 200)
                ->push(['message' => 'Bundle reply quota exceeded for this test account.'], 400),
        ]);

        $this->expectException(BundleSocialClientException::class);

        app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $context['user'],
            $context['tenant'],
        );

        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $context['draft']->refresh()->publish_status);
        $this->assertSame(false, (bool) $context['review']->refresh()->has_owner_answer);
    }

    public function test_publisher_enforces_tenant_and_location_scope(): void
    {
        $context = $this->connectedContext();
        $otherTenant = $this->createTenant();
        $otherUser = $this->createUser($otherTenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(AuthorizationException::class);

        app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $otherUser,
            $otherTenant,
        );

        Http::assertNothingSent();
    }

    public function test_review_resource_contains_manual_bundle_actions_and_sensitive_guard(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertStringContainsString('Post reply to Google', $source);
        $this->assertStringContainsString('Connect Google Business to post replies', $source);
        $this->assertStringContainsString('postReplyToGoogleAction', $source);
        $this->assertStringContainsString('connectGoogleBusinessAction', $source);
        $this->assertStringContainsString('This review may be sensitive. Confirm you want to post this reply manually.', $source);
    }

    public function test_connected_review_shows_post_action_and_hides_connect_cta(): void
    {
        $context = $this->connectedContext();
        Http::preventStrayRequests();
        Http::fake();

        $this->actingAs($context['user']);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($context['tenant']);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('postReplyToGoogle', $context['review'])
            ->assertTableActionHidden('connectGoogleBusiness', $context['review']);

        Http::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function connectedContext(bool $withDraft = true, bool $withMapping = true): array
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
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_review_id' => $externalReviewId,
            'reviewer_name' => 'Demo Reviewer',
            'review_text' => 'Great demo experience.',
            'rating' => 5,
            'is_answered' => false,
            'has_owner_answer' => false,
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

        if ($withMapping) {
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
                'metadata' => [
                    'source' => 'test',
                ],
            ]);
        }

        return [
            'tenant' => $tenant,
            'user' => $user,
            'location' => $location,
            'review' => $review,
            'draft' => $draft,
            'team_id' => $teamId,
            'account_id' => $accountId,
            'channel_id' => $channelId,
            'bundle_review_id' => $bundleReviewId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bundleReview(string $id, string $externalReviewId, string $starRating, ?string $reply = null): array
    {
        return [
            'id' => $id,
            'socialAccountId' => 'sa_demo',
            'teamId' => 'team_demo',
            'externalReviewId' => $externalReviewId,
            'reviewerDisplayName' => 'Demo Reviewer',
            'starRating' => $starRating,
            'comment' => 'Great demo experience.',
            'reviewReplyComment' => $reply,
        ];
    }
}
