<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyDraft;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use App\Services\Greplio\LocationConnectionHealthService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class BundleReviewReplyLocationScopingTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
    }

    public function test_connection_service_rejects_fake_stale_team_and_account_mapping(): void
    {
        $location = Location::factory()->create([
            'name' => 'Berăria Veche',
        ]);
        $this->createVerifiedBinding($location, 'team_0002', 'sa_0002', 'channel_'.fake()->unique()->numberBetween(100, 999999));
        Http::preventStrayRequests();
        Http::fake();

        $result = app(BundleGoogleBusinessConnectionService::class)->forLocation($location);

        $this->assertFalse($result['connected']);
        $this->assertNull($result['team_id']);
        $this->assertStringContainsString('Bundle team id', (string) $result['reason']);
        Http::assertNothingSent();
    }

    public function test_connection_service_requires_exact_location_specific_binding(): void
    {
        $location = Location::factory()->create();
        $otherLocation = Location::factory()->create([
            'tenant_id' => $location->tenant_id,
        ]);
        $otherTenant = $this->createTenant();
        $crossTenantLocation = Location::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);

        $this->createVerifiedBinding($otherLocation, 'team_'.fake()->unique()->uuid(), 'sa_'.fake()->unique()->uuid(), 'accounts/1/locations/2');
        Http::preventStrayRequests();
        Http::fake();

        $forLocation = app(BundleGoogleBusinessConnectionService::class)->forLocation($location);
        $this->assertFalse($forLocation['connected']);
        $this->assertStringContainsString('No verified primary Google Business destination', (string) $forLocation['reason']);

        $forOtherLocation = app(BundleGoogleBusinessConnectionService::class)->forLocation($otherLocation);
        $this->assertTrue($forOtherLocation['connected']);

        $forCrossTenant = app(BundleGoogleBusinessConnectionService::class)->forLocation($crossTenantLocation);
        $this->assertFalse($forCrossTenant['connected']);
        Http::assertNothingSent();
    }

    public function test_reviews_row_actions_are_location_specific(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $connectedLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dental Clinic Demo Postify',
        ]);
        $unconnectedLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Berăria Veche',
        ]);

        $connected = $this->createReviewWithDraft($connectedLocation);
        $this->createVerifiedBinding(
            $connectedLocation,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $connectedLocation->id),
            $connected['review'],
            $connected['draft'],
        );
        $unconnected = $this->createReviewWithDraft($unconnectedLocation);

        Http::preventStrayRequests();
        Http::fake();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('postReplyToGoogle', $connected['review'])
            ->assertTableActionHidden('connectGoogleBusiness', $connected['review'])
            ->assertTableActionHidden('postReplyToGoogle', $unconnected['review'])
            ->assertTableActionVisible('connectGoogleBusiness', $unconnected['review']);

        Http::assertNothingSent();
    }

    public function test_publisher_refuses_unconnected_location_with_clear_error_and_no_bundle_write(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Berăria Veche',
        ]);
        $context = $this->createReviewWithDraft($location);
        Http::preventStrayRequests();
        Http::fake();

        try {
            app(BundleReviewReplyPublisher::class)->publish(
                $context['review'],
                $user,
                $tenant,
            );
            $this->fail('Expected publisher to refuse an unconnected location.');
        } catch (SocialRoutingException $exception) {
            $this->assertSame('Connect Google Business for this location before posting replies.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_publisher_refuses_stale_wrong_team_mapping(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Berăria Veche',
        ]);
        $context = $this->createReviewWithDraft($location);
        $this->createVerifiedBinding($location, 'team_0002', 'sa_0002', 'channel_'.fake()->unique()->numberBetween(100, 999999), $context['review'], $context['draft']);
        Http::preventStrayRequests();
        Http::fake();

        try {
            app(BundleReviewReplyPublisher::class)->publish(
                $context['review'],
                $user,
                $tenant,
            );
            $this->fail('Expected publisher to refuse a stale/wrong Bundle team mapping.');
        } catch (SocialRoutingException $exception) {
            $this->assertSame('Connect Google Business for this location before posting replies.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_published_review_has_disabled_post_action(): void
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
        $context = $this->createReviewWithDraft($location);
        $this->createVerifiedBinding(
            $location,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $location->id),
            $context['review'],
            $context['draft'],
        );
        $context['review']->update([
            'owner_reply_text' => 'Already posted.',
            'has_owner_answer' => true,
            'is_answered' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviews::class)
            ->filterTable('view', 'all')
            ->assertTableActionVisible('postReplyToGoogle', $context['review'])
            ->assertTableActionDisabled('postReplyToGoogle', $context['review']);

        Http::assertNothingSent();
    }

    public function test_manual_publish_still_works_for_connected_location_in_mocked_tests(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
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
        $context = $this->createReviewWithDraft($location);
        $this->createVerifiedBinding($location, $teamId, $accountId, $channelId, $context['review'], $context['draft']);
        $bundleReviewId = 'bundle_review_'.fake()->uuid();
        ReviewProviderMapping::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'greplio_review_id' => $context['review']->id,
            'provider' => 'bundlesocial',
            'provider_team_id' => $teamId,
            'provider_social_account_id' => $accountId,
            'provider_review_id' => $bundleReviewId,
            'external_review_id' => $context['review']->external_review_id,
            'external_destination_id' => $channelId,
            'verification_method' => 'EXACT',
            'verified_at' => now(),
            'status' => 'eligible',
            'metadata' => ['source' => 'test'],
        ]);
        $replyText = $context['draft']->draft_text;
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$bundleReviewId.'*' => Http::sequence()
                ->push($this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE'), 200)
                ->push($this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE', $replyText), 200)
                ->push($this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE', $replyText), 200),
        ]);

        $result = app(BundleReviewReplyPublisher::class)->publish(
            $context['review'],
            $user,
            $tenant,
        );

        $this->assertTrue($result['reply_verified']);
        $this->assertSame($replyText, $result['reply_text']);
    }

    public function test_connection_health_is_location_specific(): void
    {
        $tenant = $this->createTenant();
        $connectedLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dental Clinic Demo Postify',
        ]);
        $staleLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Berăria Veche',
        ]);
        foreach ([$connectedLocation, $staleLocation] as $location) {
            ExternalLocationIdentity::query()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'provider_slug' => 'google',
                'provider_location_id' => 'ChIJ'.$location->id.'TestPlace',
                'place_id' => 'ChIJ'.$location->id.'TestPlace',
                'cid' => '9132139443784924161',
                'last_verified_at' => now(),
            ]);
        }

        $this->createVerifiedBinding(
            $connectedLocation,
            'team_'.fake()->unique()->uuid(),
            'sa_'.fake()->unique()->uuid(),
            'accounts/113955601912219533478/locations/'.(5000000 + $connectedLocation->id),
        );
        $this->createVerifiedBinding($staleLocation, 'team_0002', 'sa_0002', 'channel_'.fake()->unique()->numberBetween(100, 999999));

        Http::preventStrayRequests();
        Http::fake();

        $connectedHealth = app(LocationConnectionHealthService::class)->forLocation($connectedLocation);
        $staleHealth = app(LocationConnectionHealthService::class)->forLocation($staleLocation);

        $this->assertSame('connected', $connectedHealth['state']);
        $this->assertTrue($connectedHealth['posting_ready']);
        $this->assertTrue($connectedHealth['review_reply_ready']);
        $this->assertSame('connected', $connectedHealth['google_state']);

        $this->assertSame('setup_required', $staleHealth['google_state']);
        $this->assertFalse($staleHealth['posting_ready']);
        $this->assertFalse($staleHealth['review_reply_ready']);

        Http::assertNothingSent();
    }

    /**
     * @return array{review: Review, draft: ReviewReplyDraft}
     */
    private function createReviewWithDraft(Location $location): array
    {
        $review = Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_review_id' => 'accounts/'.$location->id.'/reviews/'.fake()->uuid(),
            'reviewer_name' => 'Demo Reviewer',
            'review_text' => 'Great demo experience.',
            'rating' => 5,
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);
        $draft = ReviewReplyDraft::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'draft_text' => 'Thank you for your kind review. We appreciate you taking the time to share your experience.',
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
        ]);

        return ['review' => $review, 'draft' => $draft];
    }

    private function createVerifiedBinding(
        Location $location,
        string $teamId,
        string $accountId,
        string $channelId,
        ?Review $review = null,
        ?ReviewReplyDraft $draft = null,
        bool $withMapping = false,
    ): void {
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

        if ($withMapping && $review !== null && $draft !== null) {
            ReviewProviderMapping::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'greplio_review_id' => $review->id,
                'provider' => 'bundlesocial',
                'provider_team_id' => $teamId,
                'provider_social_account_id' => $accountId,
                'provider_review_id' => 'bundle_review_'.fake()->uuid(),
                'external_review_id' => $review->external_review_id,
                'external_destination_id' => $channelId,
                'verification_method' => 'EXACT',
                'verified_at' => now(),
                'status' => 'eligible',
                'metadata' => ['source' => 'test'],
            ]);
        }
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
