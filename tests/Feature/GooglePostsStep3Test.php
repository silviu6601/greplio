<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\ListGooglePosts;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\Pages\ListLocationContentIdeas;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Jobs\Greplio\GenerateGooglePostImageJob;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GooglePostTextGenerator;
use App\Services\Greplio\VerifiedGooglePostImageService;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Grid;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;

class GooglePostsStep3Test extends FeatureTest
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

    // ── MANUAL ─────────────────────────────────────────────

    public function test_manual_post_from_scratch_with_location_selection(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Sunday brunch',
                'suggested_post_text' => 'Sunday brunch every Sunday from 10:00.',
                'post_image_url' => 'https://example.test/brunch.jpg',
                'language_code' => 'en',
                'confirmation' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()->latest('id')->first();
        $this->assertNotNull($post);
        $this->assertSame($location->id, $post->location_id);
        $this->assertSame('manual', $post->post_source);
        $this->assertSame('Sunday brunch every Sunday from 10:00.', $post->suggested_post_text);
        $this->assertSame(BundleGooglePostPublisher::STATUS_READY, $post->publish_status);
    }

    public function test_composer_publish_now_sends_to_bundle_after_create(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $this->fakeBundle();

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Brunch is served every Sunday.',
                'post_image_url' => 'https://example.test/brunch.jpg',
                'language_code' => 'en',
                'publish_mode' => 'publish_now',
                'confirmation' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();
        $this->assertSame('submitted', $post->publish_status);
        $this->assertSame('post_123', $post->provider_post_id);
        $this->assertNull($post->published_at);
    }

    public function test_composer_schedule_sends_to_bundle_after_create_in_location_timezone(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'timezone' => 'Europe/Bucharest',
        ]);
        $this->verifiedBinding($location);
        $this->fakeBundle(postId: 'post_456', postStatus: 'SCHEDULED');

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Brunch is served every Sunday.',
                'post_image_url' => 'https://example.test/brunch.jpg',
                'language_code' => 'ro',
                'publish_mode' => 'schedule',
                'scheduled_for' => '2026-12-01 10:00',
                'confirmation' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();
        $this->assertSame('scheduled', $post->publish_status);
        $this->assertSame('2026-12-01 08:00:00', $post->scheduled_for->utc()->format('Y-m-d H:i:s'));

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/post')) {
                return false;
            }

            $payload = $request->data();

            return ($payload['status'] ?? null) === 'SCHEDULED'
                && ($payload['postDate'] ?? null) === '2026-12-01T08:00:00+00:00';
        });
    }

    public function test_ai_text_can_be_edited_manually_after_generation(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'AI draft copy for the post.',
                            'cta_type' => null,
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);
        $post->update(['suggested_post_text' => $result['post_text']]);

        $this->assertSame('AI draft copy for the post.', $post->fresh()->suggested_post_text);

        $post->update(['suggested_post_text' => 'Customer edited final copy.']);

        $this->assertSame('Customer edited final copy.', $post->fresh()->suggested_post_text);
    }

    // ── SOURCE: IDEA ───────────────────────────────────────

    public function test_create_from_idea_preselects_location_and_provenance(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6.',
        ]);

        request()->query->set('idea_id', (string) $idea->id);

        $requestedLocation = new \ReflectionMethod(GooglePostResource::class, 'requestedLocationId');
        $requestedLocation->setAccessible(true);
        $this->assertSame($location->id, $requestedLocation->invoke(null));

        $requestedKind = new \ReflectionMethod(GooglePostResource::class, 'requestedSourceKind');
        $requestedKind->setAccessible(true);
        $this->assertSame('idea_source', $requestedKind->invoke(null));

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'source_kind' => 'idea_source',
                'source_idea_id' => $idea->id,
                'post_type' => 'update',
                'suggested_post_text' => 'Sunday brunch is here.',
                'language_code' => 'en',
                'confirmation' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($post);
        $this->assertSame($location->id, $post->location_id);
        $this->assertSame('idea_source', $post->post_source);
        $this->assertSame($idea->id, $post->post_source_record_id);
    }

    public function test_idea_content_grounds_ai_text(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Live music every Friday from 19:00.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => 'Join us for live music on Fridays.']),
                    ]],
                ]],
            ]),
        ]);

        app(GooglePostTextGenerator::class)->generate($post);

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'Live music every Friday from 19:00.'));
    }

    public function test_idea_photos_are_offered_as_image_options(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        Storage::fake('public');
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $idea->addMedia(UploadedFile::fake()->image('food1.jpg'))->toMediaCollection('idea_photos');
        $idea->addMedia(UploadedFile::fake()->image('food2.jpg'))->toMediaCollection('idea_photos');

        request()->query->set('idea_id', (string) $idea->id);

        $requestedPhoto = new \ReflectionMethod(GooglePostResource::class, 'requestedIdeaPhotoUrl');
        $requestedPhoto->setAccessible(true);
        $this->assertSame($idea->getFirstMediaUrl('idea_photos'), $requestedPhoto->invoke(null));

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'source_kind' => 'idea_source',
                'source_idea_id' => $idea->id,
            ])
            ->assertSee('Photo 1')
            ->assertSee('Photo 2');
    }

    // ── SOURCE: SUGGESTION ─────────────────────────────────

    public function test_create_from_suggestion_preserves_location_and_context(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $source = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'review_driven_content',
            'title' => 'Repeat visitors love the patio',
            'summary' => 'Recent reviews mention the patio.',
            'suggested_post_text' => 'Enjoy our patio this season.',
            'status' => 'needs_verification',
            'metadata' => ['verify_before_publishing' => 'Confirm patio is open this season.'],
        ]);

        request()->query->set('suggestion_id', (string) $source->id);

        $requestedLocation = new \ReflectionMethod(GooglePostResource::class, 'requestedLocationId');
        $requestedLocation->setAccessible(true);
        $this->assertSame($location->id, $requestedLocation->invoke(null));

        $requestedKind = new \ReflectionMethod(GooglePostResource::class, 'requestedSourceKind');
        $requestedKind->setAccessible(true);
        $this->assertSame('profile_opportunity', $requestedKind->invoke(null));

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'source_kind' => 'profile_opportunity',
                'source_suggestion_id' => $source->id,
                'suggested_post_text' => 'Enjoy our patio this season.',
                'post_type' => 'update',
                'language_code' => 'en',
                'confirmation' => true,
            ])
            ->assertSee('Needs verification')
            ->assertSee('Confirm patio is open this season.')
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($post);
        $this->assertSame($location->id, $post->location_id);
        $this->assertSame('review_driven', $post->post_source);
        $this->assertSame($source->id, $post->post_source_record_id);
    }

    public function test_suggestion_context_grounds_ai_text(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $source = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'seasonal_content',
            'title' => 'Holiday hours',
            'reason' => 'Seasonal posting opportunity.',
            'evidence' => [['source' => 'post_cadence', 'detail' => 'No recent post']],
            'suggested_post_text' => 'Holiday hours are available on our profile.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'profile_opportunity',
            'post_source_record_id' => $source->id,
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => 'Check our holiday hours.']),
                    ]],
                ]],
            ]),
        ]);

        app(GooglePostTextGenerator::class)->generate($post);

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'Holiday hours'));
    }

    // ── IMAGE ──────────────────────────────────────────────

    public function test_upload_jpeg_png_webp_accepted(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);

        $post->addMedia(UploadedFile::fake()->image('photo.jpg'))->toMediaCollection('post_image');
        $post->clearMediaCollection('post_image');
        $post->addMedia(UploadedFile::fake()->image('photo.png'))->toMediaCollection('post_image');
        $post->clearMediaCollection('post_image');
        $post->addMedia(UploadedFile::fake()->image('photo.webp'))->toMediaCollection('post_image');

        $this->assertSame('image/webp', $post->getMedia('post_image')->first()->mime_type);
    }

    public function test_invalid_upload_type_is_rejected(): void
    {
        $this->expectException(FileUnacceptableForCollection::class);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);

        $post->addMedia(UploadedFile::fake()->create('notes.txt', 10))->toMediaCollection('post_image');
    }

    public function test_image_can_be_replaced_and_removed(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);

        $post->addMedia(UploadedFile::fake()->image('first.jpg'))->toMediaCollection('post_image');
        $this->assertCount(1, $post->getMedia('post_image'));

        $post->clearMediaCollection('post_image');
        $this->assertCount(0, $post->getMedia('post_image'));

        $post->fresh()->addMedia(UploadedFile::fake()->image('second.jpg'))->toMediaCollection('post_image');
        $this->assertCount(1, $post->fresh()->getMedia('post_image'));
        $this->assertNotNull($post->fresh()->getFirstMediaUrl('post_image'));
    }

    public function test_ai_image_generation_is_durable_and_regenerable(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))]],
            ]),
        ]);

        $first = app(GooglePostImageGenerator::class)->generate($post);
        $second = app(GooglePostImageGenerator::class)->generate($post);

        Storage::disk('public')->assertExists($first['path']);
        Storage::disk('public')->assertExists($second['path']);
        $this->assertNotSame($first['path'], $second['path']);
    }

    // ── AI ─────────────────────────────────────────────────

    public function test_ai_text_uses_approved_business_facts(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationGrowthPlan::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'planned_services' => ['Rooftop dining'],
            'planned_offers' => ['Weekday lunch special'],
        ]);
        $post = $this->makePost($location);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => 'Rooftop dining is available.']),
                    ]],
                ]],
            ]),
        ]);

        app(GooglePostTextGenerator::class)->generate($post);

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'Rooftop dining')
            && str_contains((string) $request->body(), 'Weekday lunch special'));
    }

    public function test_ai_text_uses_brand_voice(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::query()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'friendly local voice',
        ]);
        $post = $this->makePost($location);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => 'Warm copy.']),
                    ]],
                ]],
            ]),
        ]);

        app(GooglePostTextGenerator::class)->generate($post);

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'friendly local voice'));
    }

    public function test_romanian_location_uses_romanian_language_configuration(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'country' => 'RO',
            'timezone' => 'Europe/Bucharest',
        ]);
        $post = $this->makePost($location);

        $this->assertSame('ro', app(BundleGooglePostPublisher::class)->defaultLanguage($post));

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => 'Postare în limba română.']),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);
        $this->assertStringContainsString('limba română', $result['post_text']);

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), '\"language\":\"ro\"'));
    }

    public function test_ai_prompt_forbids_inventing_unsupported_facts(): void
    {
        $source = file_get_contents((new \ReflectionClass(GooglePostTextGenerator::class))->getFileName());

        $this->assertStringContainsString('Do NOT invent services, offers, prices, events, hours, medical claims', $source);
        $this->assertStringContainsString('testimonials, guarantees', $source);
        $this->assertStringContainsString('If a fact is uncertain, omit it', $source);
    }

    public function test_business_profile_snapshot_and_business_type_are_used(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'business_name' => $location->name,
            'primary_category' => 'Italian restaurant',
            'description' => 'Family-run Italian restaurant.',
            'rating' => 4.7,
            'review_count' => 132,
            'synced_at' => now(),
        ]);
        $post = $this->makePost($location);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['post_text' => 'Italian food in town.']),
                    ]],
                ]],
            ]),
        ]);

        app(GooglePostTextGenerator::class)->generate($post);

        Http::assertSent(fn ($request): bool => str_contains((string) $request->body(), 'Italian restaurant')
            && str_contains((string) $request->body(), 'Family-run Italian restaurant.'));
    }

    // ── PREVIEW ────────────────────────────────────────────

    public function test_preview_shows_image_exact_text_and_cta(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Exact final post copy for the customer.',
                'post_image_url' => 'https://example.test/preview.jpg',
                'cta_type' => 'LEARN_MORE',
                'cta_url' => 'https://example.test/menu',
                'language_code' => 'en',
                'confirmation' => true,
            ])
            ->assertSee('Exact final post copy for the customer.')
            ->assertSee('https://example.test/preview.jpg')
            ->assertSee('Learn more')
            ->assertSee('https://example.test/menu')
            ->assertSee('Google post')
            ->assertSee($location->name);
    }

    // ── BUNDLE ─────────────────────────────────────────────

    public function test_verified_destination_is_required(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);
        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('destination', (string) $assertion['reason']);
    }

    public function test_media_uploaded_first_then_post_created_with_upload_id(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location);
        $post->addMedia(UploadedFile::fake()->image('post.jpg', 640, 480))->toMediaCollection('post_image');

        $this->fakeBundle();

        $published = app(BundleGooglePostPublisher::class)->publish($post, 'now');

        $this->assertSame('submitted', $published->publish_status);
        $this->assertSame('upload_abc', $published->bundle_upload_id);
        $this->assertSame('post_123', $published->provider_post_id);
        $this->assertNull($published->published_at);
        $this->assertNull($published->provider_confirmed_at);

        Http::assertSentInOrder([
            fn ($request) => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload'),
            fn ($request) => str_contains($request->url(), 'api.bundle.social.test/api/v1/post'),
        ]);
    }

    public function test_publish_now_uses_authoritative_payload(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, [
            'post_type' => 'offer',
            'offer_coupon_code' => 'WELCOME20',
            'cta_type' => 'SHOP',
            'cta_url' => 'https://example.test/shop',
            'language_code' => 'en',
        ]);
        $post->addMedia(UploadedFile::fake()->image('post.jpg', 640, 480))->toMediaCollection('post_image');

        $this->fakeBundle();

        $before = now()->subSecond();
        app(BundleGooglePostPublisher::class)->publish($post, 'now');

        Http::assertSent(function ($request) use ($before): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/post')) {
                return false;
            }

            $payload = $request->data();
            $gbp = $payload['data']['GOOGLE_BUSINESS'] ?? [];
            $postDate = Carbon::parse($payload['postDate'] ?? null);

            return ($payload['status'] ?? null) === 'SCHEDULED'
                && $postDate->gte($before)
                && ($gbp['topicType'] ?? null) === 'OFFER'
                && ($gbp['offerCouponCode'] ?? null) === 'WELCOME20'
                && ($gbp['callToActionType'] ?? null) === 'SHOP'
                && ($gbp['callToActionUrl'] ?? null) === 'https://example.test/shop'
                && ($gbp['uploadIds'] ?? []) === ['upload_abc'];
        });
    }

    public function test_cta_requires_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, [
            'cta_type' => 'LEARN_MORE',
            'cta_url' => null,
        ]);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);
        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('call to action requires a URL', (string) $assertion['reason']);
    }

    public function test_schedule_uses_location_timezone_and_utc_post_date(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'timezone' => 'Europe/Bucharest',
        ]);
        $this->verifiedBinding($location);
        $local = Carbon::parse('2026-12-01 10:00:00', 'Europe/Bucharest');
        $post = $this->makePost($location, [
            'scheduled_for' => $local->copy()->utc(),
            'language_code' => 'ro',
        ]);

        $this->fakeBundle(postId: 'post_456', postStatus: 'SCHEDULED');

        $published = app(BundleGooglePostPublisher::class)->publish($post, 'schedule');

        $this->assertSame('scheduled', $published->publish_status);
        $this->assertNotSame('published', $published->publish_status);

        Http::assertSent(function ($request) use ($local): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/post')) {
                return false;
            }

            $payload = $request->data();
            $postDate = Carbon::parse($payload['postDate'] ?? null);

            return ($payload['status'] ?? null) === 'SCHEDULED'
                && $postDate->equalTo($local->copy()->utc())
                && ($payload['data']['GOOGLE_BUSINESS']['languageCode'] ?? null) === 'ro';
        });
    }

    public function test_past_schedule_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, [
            'scheduled_for' => now()->subHour(),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('future');
        app(BundleGooglePostPublisher::class)->publish($post, 'schedule');
    }

    public function test_duplicate_submit_is_blocked(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['publish_status' => 'submitted', 'provider_post_id' => 'post_123']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already submitted');
        app(BundleGooglePostPublisher::class)->publish($post);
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

    public function test_changed_image_triggers_new_upload_and_old_upload_never_reused(): void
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
    }

    // ── IMAGE DIMENSIONS ──────────────────────────────────

    public function test_249x249_image_is_rejected_before_publish(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);
        $this->attachImageBytes($post, $this->imageBytes(249, 249));

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('250', (string) $assertion['reason']);
    }

    public function test_image_with_width_below_250_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);
        $this->attachImageBytes($post, $this->imageBytes(200, 400));

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('250', (string) $assertion['reason']);
    }

    public function test_image_with_height_below_250_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location);
        $this->attachImageBytes($post, $this->imageBytes(400, 200));

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('250', (string) $assertion['reason']);
    }

    public function test_250x250_image_is_accepted(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location);
        $this->attachImageBytes($post, $this->imageBytes(250, 250));

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertTrue($assertion['ok']);
    }

    public function test_normal_ai_generated_image_is_accepted(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location);

        $path = 'google-posts/2026/08/25/ai-1024.png';
        Storage::disk('public')->put($path, $this->imageBytes(1024, 1024));
        $post->update(['generated_image_path' => $path]);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post->fresh());

        $this->assertTrue($assertion['ok']);
    }

    public function test_source_image_is_validated_before_publish(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $idea->addMediaFromString($this->imageBytes(200, 200))
            ->usingFileName('source.jpg')
            ->toMediaCollection('idea_photos');

        $post = $this->makePost($location, [
            'post_image_url' => $idea->getFirstMediaUrl('idea_photos'),
        ]);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('250', (string) $assertion['reason']);
    }

    // ── FUTURE SCHEDULE RECONCILIATION ────────────────────

    public function test_future_scheduled_post_stays_scheduled_without_burning_attempts(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'publish_status' => 'scheduled',
            'provider_post_id' => 'post_789',
            'scheduled_for' => now()->addDay(),
            'next_reconcile_at' => now()->addDay(),
            'reconcile_attempts' => 0,
        ]);

        Http::fake();
        $this->artisan('greplio:reconcile-google-posts', ['--tenant-id' => $tenant->id])->assertSuccessful();

        $post->refresh();
        $this->assertSame('scheduled', $post->publish_status);
        $this->assertSame(0, $post->reconcile_attempts);
        Http::assertNothingSent();

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);
        $this->assertSame('scheduled', $post->publish_status);
        $this->assertSame(0, $post->reconcile_attempts);
        $this->assertTrue($post->next_reconcile_at->equalTo($post->scheduled_for));
    }

    public function test_due_scheduled_post_becomes_eligible_for_reconciliation(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'publish_status' => 'scheduled',
            'provider_post_id' => 'post_789',
            'scheduled_for' => now()->subMinute(),
            'next_reconcile_at' => now()->subMinute(),
            'reconcile_attempts' => 0,
        ]);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_789', 'status' => 'PROCESSING']),
        ]);

        $this->artisan('greplio:reconcile-google-posts', ['--tenant-id' => $tenant->id])->assertSuccessful();

        $post->refresh();
        $this->assertSame('publishing', $post->publish_status);
        $this->assertSame(1, $post->reconcile_attempts);
        $this->assertNotNull($post->next_reconcile_at);
    }

    public function test_due_pending_post_follows_bounded_backoff(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'publish_status' => 'scheduled',
            'provider_post_id' => 'post_789',
            'scheduled_for' => now()->subMinutes(5),
            'next_reconcile_at' => now()->subMinute(),
            'reconcile_attempts' => 47,
        ]);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_789', 'status' => 'PROCESSING']),
        ]);

        $this->artisan('greplio:reconcile-google-posts', ['--tenant-id' => $tenant->id])->assertSuccessful();

        $post->refresh();
        $this->assertSame('publishing', $post->publish_status);
        $this->assertSame(48, $post->reconcile_attempts);
        $this->assertNull($post->next_reconcile_at);

        Http::fake();
        $this->artisan('greplio:reconcile-google-posts', ['--tenant-id' => $tenant->id])->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_future_scheduled_post_confirms_published_only_on_posted(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'publish_status' => 'scheduled',
            'provider_post_id' => 'post_789',
            'scheduled_for' => now()->addDay(),
        ]);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_789', 'status' => 'POSTED']),
        ]);

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);

        $this->assertSame('scheduled', $post->publish_status);
        $this->assertNull($post->published_at);
        Http::assertNothingSent();

        $post->update(['scheduled_for' => now()->subMinute(), 'next_reconcile_at' => now()->subMinute()]);
        $post = app(BundleGooglePostPublisher::class)->reconcile($post->fresh());

        $this->assertSame('published', $post->publish_status);
        $this->assertNotNull($post->published_at);
    }

    // ── RECONCILIATION ─────────────────────────────────────

    public function test_api_acceptance_never_marks_published(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location);
        $post->addMedia(UploadedFile::fake()->image('post.jpg', 640, 480))->toMediaCollection('post_image');

        $this->fakeBundle();

        $published = app(BundleGooglePostPublisher::class)->publish($post, 'now');

        $this->assertNotSame('published', $published->publish_status);
        $this->assertNull($published->published_at);
    }

    public function test_scheduled_is_not_published(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, [
            'scheduled_for' => now()->addDay(),
            'publish_status' => 'scheduled',
            'provider_post_id' => 'post_456',
        ]);

        $this->assertSame('scheduled', $post->publish_status);
        $this->assertNull($post->published_at);
        $this->assertSame('Scheduled', GooglePostResource::customerStatusLabel($post->publish_status));
    }

    public function test_pending_status_stays_publishing(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, ['provider_post_id' => 'post_123']);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'PROCESSING']),
        ]);

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);

        $this->assertSame('publishing', $post->publish_status);
        $this->assertNull($post->published_at);
        $this->assertNotNull($post->next_reconcile_at);
    }

    public function test_publish_now_post_reported_scheduled_by_provider_stays_publishing(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'provider_post_id' => 'post_123',
            'publish_status' => 'submitted',
            'scheduled_for' => null,
        ]);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'SCHEDULED']),
        ]);

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);

        $this->assertSame('publishing', $post->publish_status);
        $this->assertNotSame('scheduled', $post->publish_status);
    }

    public function test_confirmation_becomes_published_with_timestamps(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'provider_post_id' => 'post_123',
            'publish_attempted_at' => now(),
        ]);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'POSTED']),
        ]);

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);

        $this->assertSame('published', $post->publish_status);
        $this->assertNotNull($post->published_at);
        $this->assertNotNull($post->provider_confirmed_at);
        $this->assertNotNull($post->publish_attempted_at);
    }

    public function test_rejection_becomes_needs_attention(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, ['provider_post_id' => 'post_123']);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'ERROR', 'message' => 'Google rejected the image.']),
        ]);

        $post = app(BundleGooglePostPublisher::class)->reconcile($post);

        $this->assertSame('needs_attention', $post->publish_status);
        $this->assertNull($post->published_at);
        $this->assertStringContainsString('rejected', (string) $post->provider_rejected_reason);
        $this->assertSame('Needs attention', GooglePostResource::customerStatusLabel($post->publish_status));
    }

    public function test_reconciliation_runs_without_customer_action(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'provider_post_id' => 'post_123',
            'publish_status' => 'submitted',
            'next_reconcile_at' => now()->subMinute(),
        ]);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'POSTED']),
        ]);

        $this->artisan('greplio:reconcile-google-posts')->assertSuccessful();

        $this->assertSame('published', $post->fresh()->publish_status);

        $console = file_get_contents(base_path('routes/console.php'));
        $this->assertStringContainsString("Schedule::command('greplio:reconcile-google-posts')", $console);
        $this->assertStringContainsString('->everyFiveMinutes()', $console);
        $this->assertStringContainsString('->withoutOverlapping()', $console);
    }

    public function test_failed_retry_attempts_are_bounded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'provider_post_id' => 'post_123',
            'reconcile_attempts' => 48,
            'publish_status' => 'submitted',
        ]);

        Http::fake([
            'api.bundle.social.test/*' => Http::response(['id' => 'post_123', 'status' => 'PROCESSING']),
        ]);

        $this->artisan('greplio:reconcile-google-posts', ['--json' => true])->assertSuccessful();

        Http::assertNothingSent();
    }

    // ── REGRESSION / HANDSOFF ──────────────────────────────

    public function test_sources_page_boots(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        Livewire::test(ListLocationContentIdeas::class)
            ->assertOk()
            ->assertSee('Content Sources');
    }

    public function test_suggestions_page_boots(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
        ]);

        Livewire::test(ListLocationSeoSuggestions::class)
            ->assertOk()
            ->assertSee('Suggestions');
    }

    public function test_source_handoff_targets_composer(): void
    {
        $source = file_get_contents((new \ReflectionClass(LocationContentIdeaResource::class))->getFileName());

        $this->assertStringContainsString("GooglePostResource::getUrl('create').'?idea_id='", $source);
    }

    public function test_suggestion_handoff_targets_composer(): void
    {
        $source = file_get_contents((new \ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("GooglePostResource::getUrl('create').'?suggestion_id='", $source);
    }

    public function test_google_posts_list_boots_and_uses_state_aware_labels(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'suggested_post_text' => 'Ready post copy.',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
            'post_image_url' => 'https://example.test/ready.jpg',
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'suggested_post_text' => 'Draft post copy.',
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
        ]);

        Livewire::test(ListGooglePosts::class)
            ->assertOk()
            ->assertSee('Ready post copy.')
            ->assertSee('Draft post copy.')
            ->assertSee('Review & publish')
            ->assertSee('Edit');
    }

    public function test_all_external_calls_are_mocked(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location);
        $post->addMedia(UploadedFile::fake()->image('post.jpg', 640, 480))->toMediaCollection('post_image');

        $this->fakeBundle();
        app(BundleGooglePostPublisher::class)->publish($post, 'now');

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'api.bundle.social.test');
        });
        Http::assertSentCount(2);
    }

    // ── STEP 3.2: COMPOSER UX ─────────────────────────────

    public function test_real_generated_image_preview_resolves_to_storage_url(): void
    {
        Storage::fake('public');
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $path = 'google-posts/test/sample.png';
        Storage::disk('public')->put($path, $this->imageBytes(640, 400));

        $post = $this->makePost($location, [
            'generated_image_path' => $path,
            'post_image_url' => null,
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        $url = GooglePostResource::selectedImageUrlFromData($post->toArray(), $post);

        $this->assertNotNull($url);
        $this->assertStringContainsString('/storage/google-posts/test/sample.png', $url);

        Livewire::test(EditGooglePost::class, ['record' => $post->id])
            ->assertOk()
            ->assertSee('/storage/google-posts/test/sample.png');
    }

    public function test_customer_form_has_no_image_url_field_or_provider_ids(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm(['location_id' => $location->id])
            ->assertDontSee(__('Image URL'))
            ->assertDontSee('bundle_upload_id')
            ->assertDontSee('provider_post_id')
            ->assertDontSee('upload id');
    }

    public function test_update_post_type_hides_event_and_offer_fields(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
            ])
            ->assertSchemaComponentHidden('event_title')
            ->assertSchemaComponentHidden('offer_coupon_code');
    }

    public function test_event_post_type_shows_event_fields_only(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'event',
            ])
            ->assertSchemaComponentVisible('event_title')
            ->assertSchemaComponentVisible('event_start_date')
            ->assertSchemaComponentHidden('offer_coupon_code');
    }

    public function test_offer_post_type_shows_offer_fields_only(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'offer',
            ])
            ->assertSchemaComponentVisible('offer_coupon_code')
            ->assertSchemaComponentVisible('offer_redeem_online_url')
            ->assertSchemaComponentHidden('event_title');
    }

    public function test_language_defaults_from_location_and_can_be_overridden(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'country' => 'RO',
            'timezone' => 'Europe/Bucharest',
        ]);

        Livewire::test(CreateGooglePost::class)
            ->set('data.location_id', $location->id)
            ->assertSet('data.language_code', 'ro')
            ->set('data.language_code', 'de')
            ->assertSet('data.language_code', 'de')
            ->fillForm([
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Brunch copy.',
                'post_image_url' => 'https://example.test/brunch.jpg',
                'language_code' => 'de',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->latest('id')->first();

        $this->assertNotNull($post);
        $this->assertSame('de', $post->language_code);
    }

    public function test_preview_shows_human_cta_label_rather_than_enum(): void
    {
        $this->assertSame('Learn more', GooglePostResource::ctaLabel('LEARN_MORE'));
        $this->assertSame('Book', GooglePostResource::ctaLabel('BOOK'));
        $this->assertNull(GooglePostResource::ctaLabel('UNKNOWN'));

        $html = GooglePostResource::publishConfirmationHtml([
            'location_id' => 1,
            'post_type' => 'update',
            'suggested_post_text' => 'Confirmation copy.',
            'cta_type' => 'LEARN_MORE',
            'cta_url' => 'https://example.test/menu',
        ], null);

        $this->assertStringContainsString('Learn more', $html);
        $this->assertStringNotContainsString('LEARN_MORE', $html);
    }

    public function test_preview_updates_with_form_state_without_saving(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'suggested_post_text' => 'First draft copy.',
                'post_image_url' => 'https://example.test/first.jpg',
                'cta_type' => 'BOOK',
                'cta_url' => 'https://example.test/book',
                'language_code' => 'en',
            ])
            ->assertSee('First draft copy.')
            ->assertSee('https://example.test/first.jpg')
            ->assertSee('Book')
            ->set('data.suggested_post_text', 'Updated live copy.')
            ->assertSee('Updated live copy.');
    }

    public function test_photo_preview_is_compact_and_main_preview_is_single(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $html = Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'suggested_post_text' => 'Copy.',
                'post_image_url' => 'https://example.test/photo.jpg',
                'language_code' => 'en',
            ])
            ->html();

        $this->assertSame(1, substr_count($html, 'max-w-[860px]'));
        $this->assertSame(1, substr_count($html, 'aspect-video'));
    }

    public function test_save_draft_performs_no_external_write(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Draft copy for later.',
                'post_image_url' => 'https://example.test/draft.jpg',
                'language_code' => 'en',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->latest('id')->first();

        $this->assertNotNull($post);
        $this->assertSame(BundleGooglePostPublisher::STATUS_READY, $post->publish_status);
        $this->assertNull($post->provider_post_id);
        Http::assertNothingSent();
    }

    public function test_publish_action_requires_confirmation_before_external_write(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars NYC']);
        $this->verifiedBinding($location);
        $this->fakeBundle();

        $test = Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Exact copy to publish.',
                'post_image_url' => 'https://example.test/publish.jpg',
                'cta_type' => 'LEARN_MORE',
                'cta_url' => 'https://example.test/menu',
                'language_code' => 'en',
            ])
            ->assertSee(__('Publish to Google'));

        $publishAction = (new \ReflectionMethod(CreateGooglePost::class, 'getPublishAction'));
        $publishAction->setAccessible(true);
        $this->assertTrue($publishAction->invoke($test->instance())->isConfirmationRequired());

        $modalHtml = GooglePostResource::publishConfirmationHtml($test->instance()->data, null);
        $this->assertStringContainsString('This will publish this post to the connected Google Business Profile', $modalHtml);
        $this->assertStringContainsString('Rooftop Bars NYC', $modalHtml);
        $this->assertStringContainsString('Exact copy to publish.', $modalHtml);
        $this->assertStringContainsString('Learn more', $modalHtml);
        $this->assertStringNotContainsString('LEARN_MORE', $modalHtml);

        Http::assertNothingSent();

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Exact copy to publish.',
                'post_image_url' => 'https://example.test/publish.jpg',
                'cta_type' => 'LEARN_MORE',
                'cta_url' => 'https://example.test/menu',
                'language_code' => 'en',
            ])
            ->call('publishToGoogle')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->latest('id')->first();

        $this->assertNotNull($post);
        $this->assertSame('submitted', $post->publish_status);
        $this->assertSame('post_123', $post->provider_post_id);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/post'));
    }

    public function test_schedule_action_requires_future_time_in_location_timezone(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'timezone' => 'Europe/Bucharest',
        ]);
        $this->verifiedBinding($location);
        $this->fakeBundle(postId: 'post_456', postStatus: 'SCHEDULED');

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Scheduled copy.',
                'post_image_url' => 'https://example.test/schedule.jpg',
                'language_code' => 'en',
            ])
            ->call('schedule', ['scheduled_for' => '2020-01-01 10:00'])
            ->assertNotified(__('Could not schedule post.'));

        Http::assertNothingSent();
        $this->assertSame(0, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->count());

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Scheduled copy.',
                'post_image_url' => 'https://example.test/schedule.jpg',
                'language_code' => 'en',
            ])
            ->call('schedule', ['scheduled_for' => '2026-12-01 10:00'])
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->latest('id')->first();

        $this->assertNotNull($post);
        $this->assertSame('scheduled', $post->publish_status);
        $this->assertSame('2026-12-01 08:00:00', $post->scheduled_for->utc()->format('Y-m-d H:i:s'));
    }

    public function test_ready_row_has_no_direct_publish_action_and_primary_opens_editor(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        Livewire::test(ListGooglePosts::class)
            ->assertSee('Local post text.')
            ->assertSee('Review & publish')
            ->assertDontSee(__('Publish to Google'))
            ->assertTableActionExists('edit', function ($action) use ($post): bool {
                return str_contains((string) $action->getUrl(), "/google-posts/{$post->id}/edit");
            });
    }

    public function test_edit_page_boots_with_ready_dev_record_shape(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars NYC']);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6.',
        ]);
        $post = $this->makePost($location, [
            'title' => 'Sunday brunch starts September 6',
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'generated_image_path' => 'google-posts/test/dev-sample.png',
            'post_image_url' => null,
            'cta_type' => 'LEARN_MORE',
            'cta_url' => 'https://example.com/rooftop-brunch',
            'language_code' => 'en',
            'publish_status' => BundleGooglePostPublisher::STATUS_READY,
        ]);

        Livewire::test(EditGooglePost::class, ['record' => $post->id])
            ->assertOk()
            ->assertSee('Review & edit Google post')
            ->assertSee('Review the text and image before publishing to Google.')
            ->assertSee('Sunday brunch starts September 6')
            ->assertSee('Local post text.')
            ->assertSee('Rooftop Bars NYC')
            ->assertSee('Learn more')
            ->assertSee(__('Publish to Google'))
            ->assertSee(__('Schedule'));
    }

    public function test_cross_tenant_post_is_not_queryable(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $post = $this->makePost($location);

        $this->dashboardActorForTenant($tenantB);

        $this->assertSame(0, GooglePostResource::getEloquentQuery()->whereKey($post->id)->count());
    }

    public function test_ai_image_action_updates_preview_state(): void
    {
        Storage::fake('public');
        Queue::fake();
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->imageBytes(320, 320))]],
            ]),
        ]);

        /*
         * Step 29C — the create-page action saves the draft and queues the
         * durable generation; the editor preview then hydrates from the record
         * once the background job has attached the image.
         */
        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'suggested_post_text' => 'Copy for image generation.',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('photo::data::section', 'generateImage')
            ->assertHasNoFormErrors()
            ->assertNotified('Draft saved. Image generation started.');

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->firstOrFail();

        $request = app(GooglePostImageGenerationService::class)->currentFor($post);
        $this->assertNotNull($request);

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );

        Livewire::test(EditGooglePost::class, ['record' => $post->id])
            ->call('refreshGooglePostImageGeneration')
            ->assertSet('data.generated_image_path', fn (?string $path): bool => filled($path))
            ->assertSet('data.post_image_url', fn (?string $url): bool => filled($url));
    }

    // ── STEP 3.3: FULL-WIDTH ONE-COLUMN COMPOSER ─────────

    public function test_composer_has_no_three_column_grid_or_sticky_preview(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $test = Livewire::test(CreateGooglePost::class)
            ->fillForm(['location_id' => $location->id]);

        $topLevelComponents = $test->instance()->form->getComponents();
        $grids = array_filter(
            $topLevelComponents,
            fn ($component): bool => $component instanceof Grid,
        );
        $this->assertCount(0, $grids);

        $html = $test->html();
        $this->assertStringNotContainsString('lg:grid-cols-3', $html);
        $this->assertStringNotContainsString('lg:sticky', $html);
    }

    public function test_preview_section_is_full_width_and_renders_after_editor_sections(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm(['location_id' => $location->id])
            ->assertSeeInOrder([
                'Location & source',
                'Post',
                'Photo',
                'Call to action',
                'Advanced',
                'Preview',
            ]);
    }

    public function test_location_select_is_full_width_and_not_inside_a_grid(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $test = Livewire::test(CreateGooglePost::class)
            ->fillForm(['location_id' => $location->id]);

        $flat = $test->instance()->form->getFlatComponents(withHidden: true);
        $this->assertArrayHasKey('location_id', $flat);

        $parentIsGrid = false;
        $container = $flat['location_id']->getContainer();
        $parent = $container?->getParentComponent();

        while ($parent !== null) {
            if ($parent instanceof Grid) {
                $parentIsGrid = true;
                break;
            }
            $container = $parent->getContainer();
            $parent = $container?->getParentComponent();
        }

        $this->assertFalse($parentIsGrid);
        $this->assertStringContainsString('Based on', $test->html());
        $this->assertStringContainsString('Created from scratch', $test->html());
    }

    public function test_legacy_null_post_type_and_language_resolve_safely_on_edit(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'country' => 'RO',
            'timezone' => 'Europe/Bucharest',
        ]);
        $post = $this->makePost($location, [
            'post_type' => null,
            'language_code' => null,
        ]);

        Livewire::test(EditGooglePost::class, ['record' => $post->id])
            ->assertSet('data.post_type', 'update')
            ->assertSet('data.language_code', 'ro')
            ->assertSeeHtml('value="update"')
            ->assertSeeHtml('value="ro"');
    }

    public function test_legacy_null_post_type_and_language_persist_derived_values_on_save(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'country' => 'RO',
            'timezone' => 'Europe/Bucharest',
        ]);
        $post = $this->makePost($location, [
            'post_type' => null,
            'language_code' => null,
        ]);

        Livewire::test(EditGooglePost::class, ['record' => $post->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $post->refresh();
        $this->assertSame('update', $post->post_type);
        $this->assertSame('ro', $post->language_code);
    }

    public function test_stored_post_type_and_language_are_preserved_on_edit(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, [
            'post_type' => 'offer',
            'language_code' => 'de',
        ]);

        Livewire::test(EditGooglePost::class, ['record' => $post->id])
            ->assertSet('data.post_type', 'offer')
            ->assertSet('data.language_code', 'de')
            ->call('save')
            ->assertHasNoFormErrors();

        $post->refresh();
        $this->assertSame('offer', $post->post_type);
        $this->assertSame('de', $post->language_code);
    }

    public function test_photo_section_shows_clean_empty_state_without_image(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm(['location_id' => $location->id])
            ->assertSee(__('No photo selected yet.'))
            ->assertSee(__('Upload photo'));
    }

    // ── STEP 3.4: FINAL VISUAL / GROUNDING QA ─────────────

    public function test_preview_and_photo_sections_span_full_composer_width(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $html = Livewire::test(CreateGooglePost::class)
            ->fillForm(['location_id' => $location->id])
            ->html();

        foreach (['form.post::data::section', 'form.photo::data::section', 'form.preview::data::section'] as $sectionKey) {
            $pos = strrpos($html, $sectionKey);
            $this->assertNotFalse($pos, "Missing section {$sectionKey}");
            $this->assertStringContainsString(
                '--col-span-default: 1 / -1',
                substr($html, max(0, $pos - 700), 700),
                "Section {$sectionKey} must span the full composer width",
            );
        }
    }

    public function test_preview_card_is_centered_and_width_constrained(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm(['location_id' => $location->id])
            ->assertSeeHtml('mx-auto max-w-2xl')
            ->assertSee(__('Approximate preview — Google renders posts in its own format.'));
    }

    public function test_source_with_only_hours_does_not_allow_invented_booking_copy(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'website_url' => 'https://rooftopbarsnyc.com/',
        ]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6, available every Sunday 10:00-15:00.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'language_code' => 'en',
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Sunday brunch returns every Sunday from 10:00 to 15:00 starting September 6. Reserve your table on our website.',
                            'cta_type' => 'LEARN_MORE',
                            'cta_url' => 'https://rooftopbarsnyc.com/reserve',
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertStringContainsString('Sunday brunch returns', $result['post_text']);
        $this->assertStringNotContainsString('Reserve your table', $result['post_text']);
        $this->assertNull($result['cta_type']);
        $this->assertNull($result['cta_url']);
    }

    public function test_approved_booking_capability_allows_booking_language_and_cta(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'website_url' => 'https://rooftopbarsnyc.com/',
        ]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6, available every Sunday 10:00-15:00. Guests can reserve a table online.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'language_code' => 'en',
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Reserve your table on our website for Sunday brunch.',
                            'cta_type' => 'BOOK',
                            'cta_url' => 'https://rooftopbarsnyc.com/',
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertStringContainsString('Reserve your table', $result['post_text']);
        $this->assertSame('BOOK', $result['cta_type']);
        $this->assertSame('https://rooftopbarsnyc.com/', $result['cta_url']);
    }

    public function test_approved_url_grounds_learn_more_cta(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'website_url' => 'https://rooftopbarsnyc.com/',
        ]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6, available every Sunday 10:00-15:00.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'language_code' => 'en',
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Sunday brunch is back every Sunday from 10:00 to 15:00.',
                            'cta_type' => 'LEARN_MORE',
                            'cta_url' => 'https://rooftopbarsnyc.com/',
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertSame('LEARN_MORE', $result['cta_type']);
        $this->assertSame('https://rooftopbarsnyc.com/', $result['cta_url']);
    }

    public function test_ai_cta_never_invents_a_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'website_url' => 'https://rooftopbarsnyc.com/',
        ]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'language_code' => 'en',
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Sunday brunch is back.',
                            'cta_type' => 'LEARN_MORE',
                            'cta_url' => 'https://invented.example/special-offer',
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertNull($result['cta_type']);
        $this->assertNull($result['cta_url']);
    }

    public function test_generated_transactional_cta_requires_approved_capability(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'website_url' => 'https://rooftopbarsnyc.com/',
        ]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6, available every Sunday 10:00-15:00.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'language_code' => 'en',
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Sunday brunch is back.',
                            'cta_type' => 'ORDER',
                            'cta_url' => 'https://rooftopbarsnyc.com/',
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertNull($result['cta_type']);
        $this->assertNull($result['cta_url']);
    }

    public function test_manual_customer_cta_remains_allowed(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'title' => 'Brunch',
                'suggested_post_text' => 'Sunday brunch every Sunday from 10:00.',
                'post_image_url' => 'https://example.test/brunch.jpg',
                'cta_type' => 'BOOK',
                'cta_url' => 'https://example.test/book',
                'language_code' => 'en',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->latest('id')->first();

        $this->assertNotNull($post);
        $this->assertSame('BOOK', $post->cta_type);
        $this->assertSame('https://example.test/book', $post->cta_url);
    }

    public function test_ai_prompt_distinguishes_facts_from_transactional_claims(): void
    {
        $source = file_get_contents((new \ReflectionClass(GooglePostTextGenerator::class))->getFileName());

        $this->assertStringContainsString('Reserve your table', $source);
        $this->assertStringContainsString('approved_capabilities', $source);
        $this->assertStringContainsString('transactional', $source);
        $this->assertStringContainsString('Visit us this Sunday', $source);
        $this->assertStringContainsString('Never invent a CTA URL', $source);
    }

    // ── HELPERS ────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function dashboardActor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function dashboardActorForTenant(Tenant $tenant): array
    {
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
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
            'title' => 'Local post',
            'suggested_post_text' => 'Local post text.',
            'status' => 'suggested',
            'priority' => 'high',
            'post_image_url' => 'https://example.test/post.jpg',
            'post_image_alt' => 'Venue photo',
            'language_code' => 'en',
        ], $attributes));
    }

    private function attachImageBytes(LocationSeoSuggestion $post, string $bytes): void
    {
        $post->addMediaFromString($bytes)
            ->usingFileName('post-'.fake()->uuid().'.png')
            ->toMediaCollection('post_image');
    }

    private function imageBytes(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 190, 120, 60);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function fakeBundle(string $uploadId = 'upload_abc', string $postId = 'post_123', string $postStatus = 'SCHEDULED'): void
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
