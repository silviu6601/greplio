<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleGooglePostPublisher;
use Illuminate\Support\Facades\Http;

class GoogleBusinessPostWorkflowTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'test-key');
        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_publish_requires_exact_verified_destination(): void
    {
        $location = Location::factory()->create();
        $post = $this->makePost($location);

        $this->expectException(\InvalidArgumentException::class);
        app(BundleGooglePostPublisher::class)->publish($post);
    }

    public function test_publish_submits_post_with_text_and_image_to_verified_destination(): void
    {
        $location = Location::factory()->create();
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => 'https://example.test/post.jpg']);

        $this->fakeBundle();

        app(BundleGooglePostPublisher::class)->publish($post);

        $this->assertSame('submitted', $post->refresh()->publish_status);
        $this->assertSame('post_123', $post->provider_post_id);
        $this->assertSame('upload_abc', $post->bundle_upload_id);

        Http::assertSent(function ($request): bool {
            $payload = $request->data();

            return str_contains($request->url(), '/api/v1/post')
                && ($payload['teamId'] ?? '') !== ''
                && ($payload['data']['GOOGLE_BUSINESS']['text'] ?? '') === 'Local event post text.'
                && ($payload['data']['GOOGLE_BUSINESS']['uploadIds'] ?? []) === ['upload_abc']
                && ($payload['data']['GOOGLE_BUSINESS']['topicType'] ?? null) === 'STANDARD';
        });
    }

    public function test_reconcile_confirms_publication(): void
    {
        $location = Location::factory()->create();
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => 'https://example.test/post.jpg']);

        $this->fakeBundle(getStatus: 'POSTED');

        $publisher = app(BundleGooglePostPublisher::class);
        $publisher->publish($post);
        $publisher->reconcile($post->refresh());

        $this->assertSame('published', $post->refresh()->publish_status);
        $this->assertNotNull($post->published_at);
        $this->assertNotNull($post->provider_confirmed_at);
    }

    public function test_reconcile_maps_rejection(): void
    {
        $location = Location::factory()->create();
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => 'https://example.test/post.jpg']);

        $this->fakeBundle(getStatus: 'ERROR');

        $publisher = app(BundleGooglePostPublisher::class);
        $publisher->publish($post);
        $publisher->reconcile($post->refresh());

        $this->assertSame('needs_attention', $post->refresh()->publish_status);
        $this->assertSame('Google rejected the image.', $post->provider_rejected_reason);
    }

    public function test_already_submitted_post_cannot_be_published_again(): void
    {
        $location = Location::factory()->create();
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => 'https://example.test/post.jpg']);

        $this->fakeBundle();

        app(BundleGooglePostPublisher::class)->publish($post);

        $this->expectException(\InvalidArgumentException::class);
        app(BundleGooglePostPublisher::class)->publish($post->refresh());
    }

    public function test_ready_requires_copy_and_image(): void
    {
        $location = Location::factory()->create();
        $this->verifiedBinding($location);
        $post = $this->makePost($location);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);
        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('image', (string) $assertion['reason']);
    }

    public function test_cross_tenant_destination_cannot_publish(): void
    {
        $tenantA = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $tenantB = $this->createTenant();
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $this->verifiedBinding($locationB);

        $post = $this->makePost($locationA, ['post_image_url' => 'https://example.test/post.jpg']);

        $this->expectException(\InvalidArgumentException::class);
        app(BundleGooglePostPublisher::class)->publish($post);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePost(Location $location, array $attributes = []): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create(array_merge([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Local event post',
            'suggested_post_text' => 'Local event post text.',
            'status' => 'suggested',
            'priority' => 'high',
        ], $attributes));
    }

    private function fakeBundle(string $uploadId = 'upload_abc', string $postId = 'post_123', string $postStatus = 'DRAFT', ?string $getStatus = null): void
    {
        Http::fake(function ($request) use ($uploadId, $postId, $postStatus, $getStatus) {
            if (str_contains($request->url(), '/api/v1/upload')) {
                return Http::response(['id' => $uploadId, 'type' => 'image']);
            }

            if (str_contains($request->url(), '/api/v1/post')) {
                $status = $request->method() === 'GET' ? ($getStatus ?? $postStatus) : $postStatus;
                $body = ['id' => $postId, 'status' => $status];

                if ($status === 'ERROR') {
                    $body['message'] = 'Google rejected the image.';
                }

                return Http::response($body);
            }

            return Http::response([], 404);
        });
    }

    private function verifiedBinding(Location $location): void
    {
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => 'team_'.fake()->uuid(),
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio '.$location->name,
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => 'sa_'.fake()->uuid(),
            'selected_channel_id' => 'accounts/1/locations/1',
            'status' => SocialConnectionStatus::CONNECTED,
            'last_reconciled_at' => now(),
        ]);

        $destination = SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => 'accounts/1/locations/1',
            'external_destination_id' => 'accounts/1/locations/1',
            'name' => $location->name,
            'address' => 'Test address',
            'destination_identity_hash' => hash('sha256', 'accounts/1/locations/1'),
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
            'provider_channel_id' => 'accounts/1/locations/1',
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
        ]);

        ExternalLocationIdentity::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJ'.$location->id.'ReadIdentity',
            'place_id' => 'ChIJ'.$location->id.'ReadIdentity',
            'cid' => '1234567890123456789',
            'last_verified_at' => now(),
        ]);
    }
}
