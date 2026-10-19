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
use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GooglePostTextGenerator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class GoogleContentStudioPostTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'test-key');
        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.google_post_text_model', 'gpt-test');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-test');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
    }

    public function test_manual_post_record_uses_post_type_and_source(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'post_source' => 'manual',
            'post_type' => 'update',
            'suggested_post_text' => 'Sunday brunch is here.',
        ]);

        $this->assertTrue($post->isGooglePost());
        $this->assertSame('Greplio recommendation', $post->customerSourceLabel());
    }

    public function test_post_from_idea_uses_idea_provenance(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6.',
        ]);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
        ]);

        $this->assertSame('Your idea', $post->customerSourceLabel());
        $this->assertSame($idea->id, $post->sourceIdea->id);
    }

    public function test_ai_text_generation_is_grounded_in_idea(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'website_url' => 'https://rooftopbarsnyc.com/',
        ]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch every Sunday 10:00-15:00 starting September 6.',
        ]);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'post_type' => 'update',
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Join us for Sunday brunch starting September 6, every Sunday 10:00-15:00.',
                            'cta_type' => 'LEARN_MORE',
                            'cta_url' => 'https://rooftopbarsnyc.com/',
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertStringContainsString('Sunday brunch', $result['post_text']);
        $this->assertSame('LEARN_MORE', $result['cta_type']);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'openai.test/v1/responses')
                && str_contains((string) $request->body(), 'Sunday brunch every Sunday');
        });
    }

    public function test_ai_image_generation_is_stored_durably(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'suggested_post_text' => 'Welcome to our venue.',
        ]);

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))]],
            ]),
        ]);

        $image = app(GooglePostImageGenerator::class)->generate($post);

        $this->assertStringStartsWith('google-posts/', $image['path']);
        Storage::disk('public')->assertExists($image['path']);
        $this->assertStringContainsString('/storage/', $image['url']);
    }

    public function test_ready_requires_copy_and_image(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => null]);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);
        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('image', (string) $assertion['reason']);
    }

    public function test_publish_requires_exact_verified_destination(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, ['post_image_url' => 'https://example.test/post.jpg']);

        $this->expectException(\InvalidArgumentException::class);
        app(BundleGooglePostPublisher::class)->publish($post);
    }

    public function test_media_is_uploaded_before_post_with_authoritative_payload(): void
    {
        $tenant = $this->createTenant();
        /*
         * languageCode is derived from the location country, and the factory
         * randomizes country: pin it so the 'en' payload is deterministic.
         */
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'US']);
        $this->verifiedBinding($location);
        $post = $this->makePost($location);

        $post->addMedia(UploadedFile::fake()->image('post.jpg', 640, 480))->toMediaCollection('post_image');

        $this->fakeBundle();

        $published = app(BundleGooglePostPublisher::class)->publish($post);

        $this->assertSame('submitted', $published->publish_status);
        $this->assertSame('upload_abc', $published->bundle_upload_id);
        $this->assertSame('post_123', $published->provider_post_id);

        Http::assertSentInOrder([
            fn ($request) => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload'),
            fn ($request) => str_contains($request->url(), 'api.bundle.social.test/api/v1/post'),
        ]);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/post')) {
                return false;
            }

            $payload = $request->data();
            $gbp = $payload['data']['GOOGLE_BUSINESS'] ?? [];

            return ($payload['teamId'] ?? '') !== ''
                && ($gbp['uploadIds'] ?? []) === ['upload_abc']
                && ($gbp['topicType'] ?? null) === 'STANDARD'
                && ($gbp['languageCode'] ?? null) === 'en'
                && ($gbp['text'] ?? '') === 'Local event post text.'
                && ($payload['status'] ?? null) === 'SCHEDULED'
                && isset($payload['postDate']);
        });
    }

    public function test_schedule_uses_scheduled_status_and_future_post_date(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, [
            'scheduled_for' => now()->addDays(2),
            'language_code' => 'ro',
        ]);

        $this->fakeBundle(postId: 'post_456', postStatus: 'SCHEDULED');

        $published = app(BundleGooglePostPublisher::class)->publish($post, 'schedule');

        $this->assertSame('scheduled', $published->publish_status);
        $this->assertNotSame('published', $published->publish_status);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/post')) {
                return false;
            }

            $payload = $request->data();

            return ($payload['status'] ?? null) === 'SCHEDULED'
                && isset($payload['postDate'])
                && ($payload['data']['GOOGLE_BUSINESS']['languageCode'] ?? null) === 'ro';
        });
    }

    public function test_event_post_uses_event_fields(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, [
            'post_type' => 'event',
            'event_title' => 'Live music Friday',
            'event_start_date' => now()->addDays(3),
            'event_end_date' => now()->addDays(3)->addHours(3),
        ]);

        $this->fakeBundle(postId: 'post_789');

        app(BundleGooglePostPublisher::class)->publish($post);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/post')) {
                return false;
            }

            $gbp = $request->data()['data']['GOOGLE_BUSINESS'] ?? [];

            return ($gbp['topicType'] ?? null) === 'EVENT'
                && ($gbp['eventTitle'] ?? null) === 'Live music Friday'
                && isset($gbp['eventStartDate']);
        });
    }

    public function test_reconciliation_confirms_publication(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['provider_post_id' => 'post_123']);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'POSTED']),
        ]);

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);

        $this->assertSame('published', $post->publish_status);
        $this->assertNotNull($post->published_at);
        $this->assertNotNull($post->provider_confirmed_at);
        $this->assertNull($post->next_reconcile_at);
    }

    public function test_reconciliation_maps_rejection_to_needs_attention(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, ['provider_post_id' => 'post_123']);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'ERROR', 'message' => 'Google rejected the image.']),
        ]);

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);

        $this->assertSame('needs_attention', $post->publish_status);
        $this->assertStringContainsString('Google rejected', (string) $post->provider_rejected_reason);
    }

    public function test_already_submitted_post_cannot_be_published_again(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['publish_status' => 'submitted', 'provider_post_id' => 'post_123']);

        $this->expectException(\InvalidArgumentException::class);
        app(BundleGooglePostPublisher::class)->publish($post);
    }

    public function test_changed_image_triggers_new_bundle_upload(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, [
            'post_image_url' => 'https://example.test/old.jpg',
            'bundle_upload_id' => 'upload_old',
            'bundle_media_url' => 'url:https://example.test/old.jpg',
        ]);
        $post->update(['post_image_url' => 'https://example.test/new.jpg']);

        $this->fakeBundle(uploadId: 'upload_new', postId: 'post_new');

        app(BundleGooglePostPublisher::class)->publish($post);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload/from-url'));
        $this->assertSame('upload_new', $post->refresh()->bundle_upload_id);
        $this->assertSame('url:https://example.test/new.jpg', $post->bundle_media_url);
    }

    public function test_cross_tenant_destination_cannot_publish(): void
    {
        $tenantA = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $tenantB = $this->createTenant();
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $this->verifiedBinding($locationB);

        $post = $this->makePost($locationA);

        $this->expectException(\InvalidArgumentException::class);
        app(BundleGooglePostPublisher::class)->publish($post);
    }

    public function test_customer_copy_can_be_edited_after_generation(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);

        $post->update(['suggested_post_text' => 'Customer edited final copy.']);

        $this->assertSame('Customer edited final copy.', $post->refresh()->suggested_post_text);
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
            'post_image_url' => 'https://example.test/post.jpg',
            'post_image_alt' => 'Venue photo',
        ], $attributes));
    }

    private function fakeBundle(string $uploadId = 'upload_abc', string $postId = 'post_123', string $postStatus = 'DRAFT'): void
    {
        Http::fake(function ($request) use ($uploadId, $postId, $postStatus) {
            if (str_contains($request->url(), '/api/v1/upload')) {
                return Http::response(['id' => $uploadId, 'type' => 'image']);
            }

            if (str_contains($request->url(), '/api/v1/post')) {
                return Http::response(['id' => $postId, 'status' => $postStatus]);
            }

            return Http::response([], 404);
        });
    }

    private function verifiedBinding(Location $location): void
    {
        $channelId = 'accounts/1/locations/'.$location->id;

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
