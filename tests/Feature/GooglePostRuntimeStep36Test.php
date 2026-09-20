<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Jobs\Greplio\GenerateGooglePostImageJob;
use App\Models\ExternalLocationIdentity;
use App\Models\GooglePostImageGeneration;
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
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\GooglePostTextGenerator;
use App\Services\Greplio\VerifiedGooglePostImageService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Step 3.6 runtime reliability: real OpenAI text/image contract and Bundle
 * media upload resolution. All provider calls are mocked; no real writes.
 */
class GooglePostRuntimeStep36Test extends FeatureTest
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
        config()->set('services.greplio.google_post_ai_max_attempts', 2);
        config()->set('cache.default', 'array');
    }

    // ── OPENAI TEXT ────────────────────────────────────────

    public function test_suggestion_generate_text_uses_grounded_context_and_current_api_payload(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'RO']);
        $source = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'August local update',
            'summary' => 'A useful August update for this business.',
            'suggested_post_text' => 'Recommended draft copy.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'profile_opportunity',
            'post_source_record_id' => $source->id,
            'suggested_post_text' => null,
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Actualizare utilă pentru luna august.',
                            'cta_type' => null,
                            'cta_url' => null,
                            'language_code' => 'ro',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertSame('Actualizare utilă pentru luna august.', $result['post_text']);
        $this->assertSame('ro', $result['language_code']);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'openai.test/v1/responses')) {
                return false;
            }

            $payload = $request->data();

            return ($payload['model'] ?? null) === 'gpt-test'
                && ($payload['text']['format']['type'] ?? null) === 'json_schema'
                && ($payload['text']['format']['name'] ?? null) === 'google_post'
                && ($payload['text']['format']['strict'] ?? null) === true
                && in_array('post_text', $payload['text']['format']['schema']['required'] ?? [], true)
                && in_array('language_code', $payload['text']['format']['schema']['required'] ?? [], true)
                && ($payload['reasoning']['effort'] ?? null) === 'low'
                && str_contains(json_encode($payload['input']), 'August local update');
        });
    }

    public function test_idea_source_generate_text_grounds_idea_content(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $idea = LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Sunday brunch starts September 6, every Sunday 10:00-15:00.',
        ]);
        $post = $this->makePost($location, [
            'post_source' => 'idea_source',
            'post_source_record_id' => $idea->id,
            'suggested_post_text' => null,
        ]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Sunday brunch every Sunday from 10:00.',
                            'cta_type' => null,
                            'cta_url' => null,
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertSame('Sunday brunch every Sunday from 10:00.', $result['post_text']);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'openai.test/v1/responses')
            && str_contains(json_encode($request->data()), 'Sunday brunch starts September 6'));
    }

    public function test_manual_generate_text_works(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, ['post_source' => 'manual', 'suggested_post_text' => null]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'A short manual post.',
                            'cta_type' => null,
                            'cta_url' => null,
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertSame('A short manual post.', $result['post_text']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'openai.test/v1/responses'));
    }

    public function test_romanian_language_preserved(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'RO']);
        $post = $this->makePost($location, ['suggested_post_text' => null]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Un text scurt în limba română.',
                            'cta_type' => null,
                            'cta_url' => null,
                            'language_code' => 'ro',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertSame('ro', $result['language_code']);
        $this->assertSame('Un text scurt în limba română.', $result['post_text']);
        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'openai.test/v1/responses')) {
                return false;
            }

            $userContent = data_get($request->data(), 'input.1.content');
            $context = is_string($userContent) ? json_decode($userContent, true) : null;

            return ($context['post']['language'] ?? null) === 'ro';
        });
    }

    public function test_grounding_preserved_business_facts_and_idea_in_prompt(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationGrowthPlan::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'planned_services' => ['Coffee', 'Pastries'],
        ]);
        $post = $this->makePost($location, ['suggested_post_text' => null]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Coffee and pastries are served daily.',
                            'cta_type' => null,
                            'cta_url' => null,
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        app(GooglePostTextGenerator::class)->generate($post);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'openai.test/v1/responses')
            && str_contains(json_encode($request->data()), 'Coffee'));
    }

    public function test_transactional_claim_guard_still_strips_unsupported_reservation_language(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->makePost($location, ['suggested_post_text' => null]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Sunday brunch every Sunday from 10:00. Reserve your table on our website.',
                            'cta_type' => null,
                            'cta_url' => null,
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertStringNotContainsString('Reserve your table', $result['post_text']);
        $this->assertStringContainsString('Sunday brunch every Sunday from 10:00', $result['post_text']);
    }

    public function test_current_response_parsing_includes_cta_and_language(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'website_url' => 'https://coffeebar.ro']);
        $post = $this->makePost($location, ['suggested_post_text' => null]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Visit our coffee shop.',
                            'cta_type' => 'LEARN_MORE',
                            'cta_url' => 'https://coffeebar.ro',
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        $result = app(GooglePostTextGenerator::class)->generate($post);

        $this->assertSame('Visit our coffee shop.', $result['post_text']);
        $this->assertSame('LEARN_MORE', $result['cta_type']);
        $this->assertSame('https://coffeebar.ro', $result['cta_url']);
        $this->assertSame('en', $result['language_code']);
    }

    public function test_provider_400_maps_to_customer_safe_message_and_stays_internal(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'error' => [
                    'code' => 'invalid_value',
                    'message' => "Invalid value: 'object'. Supported values are: 'json_object', 'text', and 'json_schema'.",
                ],
            ], 400),
        ]);

        $test = Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('post::data::section', 'generateText');

        $this->assertNotificationBody('Could not generate text.', 'Could not generate the post. Please try again.');
        $this->assertStringNotContainsString('openai_400', $test->html());
        $this->assertStringNotContainsString('invalid_value', $test->html());
        $test->assertNotified('Could not generate text.');
    }

    public function test_duplicate_text_generation_request_is_protected(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $lock = cache()->lock('google-post-generation:google-post-text:'.$tenant->id.':'.$user->id, 120);
        $this->assertTrue($lock->get());

        Http::fake([
            'openai.test/v1/responses' => Http::response([
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'post_text' => 'Should not be generated.',
                            'cta_type' => null,
                            'cta_url' => null,
                            'language_code' => 'en',
                        ]),
                    ]],
                ]],
            ]),
        ]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('post::data::section', 'generateText')
            ->assertNotified('Generation already in progress.');

        Http::assertNothingSent();
        $lock->release();
    }

    // ── OPENAI IMAGE ───────────────────────────────────────

    public function test_generate_image_action_stores_durable_file_with_correct_mime_and_dimensions(): void
    {
        Storage::fake('public');
        Queue::fake();
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $png = $this->imageBytes(1024, 1024);

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($png)]],
            ]),
        ]);

        /*
         * Step 29C — the customer action never runs the provider inline: it
         * saves the draft, queues the durable job and returns immediately.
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

        Http::assertNothingSent();
        Queue::assertPushed(GenerateGooglePostImageJob::class);

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->firstOrFail();

        $this->runImageJobFor($post);

        $post->refresh();
        $path = $post->generated_image_path;

        $this->assertNotNull($path);
        $this->assertTrue(Storage::disk('public')->exists((string) $path));
        $this->assertStringEndsWith('.png', (string) $path);

        $absolute = Storage::disk('public')->path((string) $path);
        $this->assertSame('image/png', mime_content_type($absolute));
        $this->assertSame([1024, 1024], [getimagesize($absolute)[0], getimagesize($absolute)[1]]);
        $this->assertGreaterThan(0, (int) filesize($absolute));

        $this->assertStringContainsString((string) $path, (string) $post->post_image_url);
        $this->assertSame('ai_generated', data_get($post->metadata, 'manager.image.image_source'));
    }

    public function test_image_request_uses_output_format_and_not_response_format(): void
    {
        Storage::fake('public');
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->imageBytes(1024, 1024))]],
            ]),
        ]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('photo::data::section', 'generateImage');

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'openai.test/v1/images')) {
                return false;
            }

            $payload = $request->data();

            return ($payload['model'] ?? null) === 'gpt-image-test'
                && ($payload['output_format'] ?? null) === 'png'
                && ! array_key_exists('response_format', $payload)
                && ($payload['size'] ?? null) === '1024x1024'
                && ($payload['quality'] ?? null) === 'high';
        });
    }

    public function test_image_provider_failure_is_customer_safe(): void
    {
        Storage::fake('public');
        Queue::fake();
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'suggested_post_text' => 'Copy for a failing image request.',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('photo::data::section', 'generateImage')
            ->assertNotified('Draft saved. Image generation started.');

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->firstOrFail();

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'error' => [
                    'code' => 'unknown_parameter',
                    'message' => "Unknown parameter: 'response_format'.",
                ],
            ], 400),
        ]);

        $this->runImageJobFor($post);

        $post->refresh();
        $request = app(GooglePostImageGenerationService::class)->currentFor($post);

        $this->assertSame(GooglePostImageGeneration::STATUS_FAILED, $request->status);
        $this->assertNotNull($request->failed_at);
        $this->assertNull($post->generated_image_path);
        $this->assertSame('failed', app(GooglePostImageGenerationService::class)->uiStateFor($post));

        /* The editor shows simple copy and never leaks provider detail. */
        $html = Livewire::test(EditGooglePost::class, ['record' => $post->id])->html();
        $this->assertStringContainsString("couldn't generate the image", $html);
        $this->assertStringNotContainsString('openai_image_400', $html);
        $this->assertStringNotContainsString('response_format', $html);
    }

    public function test_image_generation_retries_on_server_error_then_succeeds(): void
    {
        Storage::fake('public');
        Queue::fake();
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'suggested_post_text' => 'Copy for a retrying image request.',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('photo::data::section', 'generateImage')
            ->assertNotified('Draft saved. Image generation started.');

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->firstOrFail();

        Http::fake([
            'openai.test/v1/images/*' => Http::sequence()
                ->push(['error' => ['code' => 'server_error', 'message' => 'internal']], 500)
                ->push([
                    'data' => [['b64_json' => base64_encode($this->imageBytes(1024, 1024))]],
                ]),
        ]);

        $this->runImageJobFor($post);

        $post->refresh();
        $this->assertNotNull($post->generated_image_path);
        $this->assertSame(
            GooglePostImageGeneration::STATUS_READY,
            app(GooglePostImageGenerationService::class)->currentFor($post)->status,
        );
        Http::assertSentCount(2);
    }

    public function test_duplicate_image_generation_request_is_protected(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $lock = cache()->lock('google-post-generation:google-post-image:'.$tenant->id.':'.$user->id, 120);
        $this->assertTrue($lock->get());

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->imageBytes(1024, 1024))]],
            ]),
        ]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('photo::data::section', 'generateImage')
            ->assertNotified('Generation already in progress.');

        Http::assertNothingSent();
        $lock->release();
    }

    private function runImageJobFor(LocationSeoSuggestion $post): void
    {
        $request = app(GooglePostImageGenerationService::class)->currentFor($post);
        $this->assertNotNull($request);

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );
    }

    // ── BUNDLE MEDIA UPLOAD ────────────────────────────────

    public function test_customer_upload_resolves_to_real_file_and_sends_correct_multipart(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => null]);
        $this->attachImageBytes($post, $this->imageBytes(640, 480));
        $teamId = SocialWorkspace::query()->where('location_id', $location->id)->first()->external_team_id;

        $this->fakeBundle(uploadId: 'upload_1', postId: 'post_1');

        app(BundleGooglePostPublisher::class)->publish($post);

        $this->assertSame('upload_1', $post->refresh()->bundle_upload_id);
        $this->assertSame('submitted', $post->publish_status);

        Http::assertSent(function ($request) use ($teamId): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/upload') || str_contains($request->url(), 'from-url')) {
                return false;
            }

            $parts = collect($request->data());
            $file = $parts->firstWhere('name', 'file');
            $teamIdPart = $parts->firstWhere('name', 'teamId');

            return $request->hasFile('file')
                && is_array($file)
                && str_ends_with((string) ($file['filename'] ?? ''), '.png')
                && str_contains((string) ($file['headers']['Content-Type'] ?? ''), 'image/png')
                && is_array($teamIdPart)
                && ($teamIdPart['contents'] ?? null) === $teamId;
        });
    }

    public function test_ai_generated_image_resolves_to_real_file_and_uploads_multipart(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $bytes = $this->imageBytes(1024, 1024);
        $path = 'google-posts/test/ai-image.png';
        Storage::disk('public')->put($path, $bytes);

        $post = $this->makePost($location, [
            'post_image_url' => null,
            'generated_image_path' => $path,
        ]);

        $this->fakeBundle(uploadId: 'upload_ai', postId: 'post_ai');

        app(BundleGooglePostPublisher::class)->publish($post);

        $this->assertSame('upload_ai', $post->refresh()->bundle_upload_id);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload')
            && ! str_contains($request->url(), 'from-url'));
    }

    public function test_source_photo_with_local_storage_url_uses_multipart_not_from_url(): void
    {
        Storage::fake('public');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $path = 'google-posts/test/source-photo.png';
        Storage::disk('public')->put($path, $this->imageBytes(800, 600));

        $post = $this->makePost($location, [
            'post_image_url' => Storage::disk('public')->url($path),
        ]);

        $this->fakeBundle(uploadId: 'upload_src', postId: 'post_src');

        app(BundleGooglePostPublisher::class)->publish($post);

        $this->assertSame('upload_src', $post->refresh()->bundle_upload_id);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload')
            && ! str_contains($request->url(), 'from-url'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload/from-url'));
    }

    public function test_external_image_url_still_uses_from_url_when_file_is_not_local(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => 'https://cdn.test/photo.jpg']);

        $this->fakeBundle(uploadId: 'upload_url', postId: 'post_url');

        app(BundleGooglePostPublisher::class)->publish($post);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload/from-url'));
    }

    public function test_upload_failure_keeps_recoverable_state_without_post_id_or_publish(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => null]);
        $this->attachImageBytes($post, $this->imageBytes(640, 480));

        Http::fake([
            'api.bundle.social.test/api/v1/upload' => Http::response([
                'error' => 'image_invalid',
                'message' => 'Image file could not be processed.',
            ], 422),
            'api.bundle.social.test/api/v1/post' => Http::response([], 500),
        ]);

        try {
            app(BundleGooglePostPublisher::class)->publish($post);
            $this->fail('Expected upload failure.');
        } catch (BundleSocialClientException $exception) {
            $this->assertStringContainsString('422', $exception->getMessage());
        }

        $post->refresh();
        $this->assertSame('failed_retryable', $post->publish_status);
        $this->assertNull($post->provider_post_id);
        $this->assertNull($post->published_at);
        $this->assertStringContainsString('Image', (string) $post->provider_rejected_reason);

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/post'));
    }

    public function test_retry_after_upload_failure_works_without_duplicate_post(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location);
        $post = $this->makePost($location, ['post_image_url' => null]);
        $this->attachImageBytes($post, $this->imageBytes(640, 480));

        Http::fake([
            'api.bundle.social.test/api/v1/upload' => Http::sequence()
                ->push(['error' => 'server_error'], 500)
                ->push(['id' => 'upload_retry']),
            'api.bundle.social.test/api/v1/post' => Http::response(['id' => 'post_retry', 'status' => 'SCHEDULED']),
        ]);

        try {
            app(BundleGooglePostPublisher::class)->publish($post);
            $this->fail('Expected first upload failure.');
        } catch (BundleSocialClientException) {
            // expected
        }

        $post->refresh();
        $this->assertSame('failed_retryable', $post->publish_status);
        $this->assertNull($post->provider_post_id);

        app(BundleGooglePostPublisher::class)->publish($post->refresh());

        $post->refresh();
        $this->assertSame('submitted', $post->publish_status);
        $this->assertSame('upload_retry', $post->bundle_upload_id);
        $this->assertSame('post_retry', $post->provider_post_id);

        Http::assertSentCount(3); // failed upload + retried upload + create-post
        $postCalls = collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/post'))
            ->count();
        $this->assertSame(1, $postCalls);
    }

    public function test_replaced_image_invalidates_old_upload_id(): void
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

        $this->assertSame('upload_new', $post->refresh()->bundle_upload_id);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.bundle.social.test/api/v1/upload/from-url'));
    }

    public function test_tenant_isolation_no_cross_tenant_fallback(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        $this->verifiedBinding($otherLocation);
        $post = $this->makePost($location, ['post_image_url' => 'https://example.test/photo.jpg']);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('destination', (string) $assertion['reason']);
        Http::assertNothingSent();
    }

    public function test_synthetic_destination_guard_still_blocks(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($location, 'team_0001');
        $post = $this->makePost($location, ['post_image_url' => 'https://example.test/photo.jpg']);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('Bundle team id', (string) $assertion['reason']);
        Http::assertNothingSent();
    }

    public function test_publish_uses_exact_verified_destination_team_id(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->verifiedBinding($locationA);
        $this->verifiedBinding($locationB);

        $post = $this->makePost($locationA, ['post_image_url' => 'https://example.test/photo.jpg']);
        $teamIdA = SocialWorkspace::query()->where('location_id', $locationA->id)->first()->external_team_id;
        $teamIdB = SocialWorkspace::query()->where('location_id', $locationB->id)->first()->external_team_id;
        $this->assertNotSame($teamIdA, $teamIdB);

        $this->fakeBundle(uploadId: 'upload_x', postId: 'post_x');

        app(BundleGooglePostPublisher::class)->publish($post);

        Http::assertSent(function ($request) use ($teamIdA): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/upload')) {
                return false;
            }

            $data = $request->data();
            $teamId = is_array($data['teamId'] ?? null)
                ? ($data['teamId']['contents'] ?? null)
                : ($data['teamId'] ?? null);

            return $teamId === $teamIdA;
        });
    }

    public function test_customer_facing_upload_failure_message_maps_to_image_copy(): void
    {
        $exception = new BundleSocialClientException('Bundle.social media upload failed with status 422: Image file could not be processed.');

        $this->assertSame('The image could not be uploaded. Try again or replace the image.', BundleGooglePostPublisher::customerFacingReason($exception));

        $missingImage = new \InvalidArgumentException('A Google Business Profile post requires an image.');
        $this->assertSame('A Google Business Profile post requires an image.', BundleGooglePostPublisher::customerFacingReason($missingImage));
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

    private function verifiedBinding(Location $location, ?string $teamIdOverride = null): void
    {
        $channelId = 'accounts/1/locations/'.$location->id;

        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamIdOverride ?? 'team_'.fake()->uuid(),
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

    private function assertNotificationBody(string $title, string $expectedBody): void
    {
        $notifications = (array) (session('filament.claimed_notifications')
            ?? session('filament.notifications')
            ?? []);

        $notification = collect($notifications)->first(
            fn (array $notification): bool => ($notification['title'] ?? null) === $title,
        );

        $this->assertNotNull($notification, "Notification '{$title}' was not found.");
        $this->assertSame($expectedBody, $notification['body'] ?? null);
    }
}
