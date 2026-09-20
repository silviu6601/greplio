<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Jobs\Greplio\GenerateGooglePostImageJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\GooglePostImageGeneration;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\VerifiedGooglePostImageService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Step 29C — "Generate image with AI" regression.
 *
 * The provider needs minutes per attempt, so generation must never run inline
 * inside a Livewire request: a brand-new post is saved as a draft and the
 * durable job is queued for that record. No external provider call happens in
 * these tests (HTTP is faked).
 */
class GooglePostImageGenerationStep29CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
        config()->set('services.greplio.google_post_image_quality', 'high');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_pixel_verification_enabled', false);
    }

    public function test_the_generate_action_on_a_new_post_queues_a_durable_generation(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'language_code' => 'en',
                'title' => 'A calm autumn check-up reminder',
                'suggested_post_text' => 'A short, useful reminder about routine dental check-ups.',
                'post_type' => 'update',
            ])
            ->call('saveDraftAndGenerateImage')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->first();

        $this->assertNotNull($post, 'The draft must be saved before generation is queued.');

        $request = app(GooglePostImageGenerationService::class)->currentFor($post);

        $this->assertNotNull($request);
        $this->assertSame(GooglePostImageGeneration::STATUS_QUEUED, $request->status);
        $this->assertSame($post->id, $request->post_id);
        Queue::assertPushed(GenerateGooglePostImageJob::class);
        Http::assertNothingSent();
    }

    public function test_a_content_idea_draft_queues_and_attaches_a_generated_image(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $idea = ContentIdea::factory()->forLocation($location, 'step29c-idea')->create([
            'status' => ContentIdea::STATUS_POST_NEXT,
            'title' => 'Back-to-school dental check-ups',
            'suggested_visual' => 'A real photo of the clinic treatment room.',
            'evidence_basis' => [['label' => 'Evergreen education', 'detail' => 'General dental guidance']],
        ]);

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        Livewire::test(CreateGooglePost::class)
            /* mount() reads the request query, so the handoff state is set the same way the Content Ideas page passes it. */
            ->set('contentIdeaId', $idea->getKey())
            ->fillForm([
                'location_id' => $location->id,
                'language_code' => 'en',
                'title' => 'Back-to-school dental check-ups',
                'suggested_post_text' => 'A calm reminder about routine prevention.',
                'post_type' => 'update',
            ])
            ->call('saveDraftAndGenerateImage')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->first();

        $this->assertNotNull($post);
        $this->assertSame('content_idea', $post->post_source);
        $this->assertSame($idea->getKey(), (int) $post->post_source_record_id);

        $this->runGenerationFor($post);

        $post->refresh();
        $request = app(GooglePostImageGenerationService::class)->currentFor($post);

        $this->assertSame(GooglePostImageGeneration::STATUS_READY, $request->status);
        $this->assertNotNull($post->generated_image_path);
        $this->assertNotNull($post->post_image_url);
        $this->assertSame('ai_generated', data_get($post->metadata, 'manager.image.image_source'));
        $this->assertTrue(Storage::disk('public')->exists($post->generated_image_path));
        $this->assertGreaterThan(0, Storage::disk('public')->size($post->generated_image_path));
    }

    public function test_an_ordinary_draft_without_a_content_idea_generates_the_same_way(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'language_code' => 'en',
                'title' => 'An ordinary manually written post',
                'suggested_post_text' => 'A normal post written by the customer.',
                'post_type' => 'update',
            ])
            ->call('saveDraftAndGenerateImage')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->first();

        $this->assertNotNull($post);
        $this->assertSame('manual', $post->post_source);

        $this->runGenerationFor($post);

        $this->assertSame(GooglePostImageGeneration::STATUS_READY, app(GooglePostImageGenerationService::class)->currentFor($post->refresh())->status);
        $this->assertNotNull($post->generated_image_path);
    }

    public function test_external_profile_photos_are_never_used_as_generation_input(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'raw_payload' => [
                'total_photos' => 741,
                'main_image' => 'https://lh3.googleusercontent.com/gps-cs-s/external-photo',
            ],
            'synced_at' => now(),
        ]);

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'language_code' => 'en',
                'title' => 'A rooftop evening post',
                'suggested_post_text' => 'An evening on the rooftop.',
                'post_type' => 'update',
            ])
            ->call('saveDraftAndGenerateImage')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', 'google_post')
            ->latest('id')
            ->firstOrFail();

        // A reference-only external photo never becomes the post image.
        $this->assertNull($post->post_image_url);
        $this->assertNull($post->generated_image_path);
        $this->assertNull($post->post_image_path);
        $this->assertSame(0, $post->getMedia('post_image')->count());
    }

    public function test_a_provider_failure_records_a_clean_failed_state(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
        ]);

        $request = app(GooglePostImageGenerationService::class)->startForPost($post, $user->id);

        Http::fake([
            'openai.test/v1/images/*' => Http::response(['error' => ['message' => 'provider exploded']], 500),
        ]);

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );

        $request->refresh();
        $post->refresh();

        $this->assertSame(GooglePostImageGeneration::STATUS_FAILED, $request->status);
        $this->assertNotNull($request->failed_at);
        $this->assertNotNull($request->failure_category);
        $this->assertNull($post->generated_image_path);
        $this->assertSame('failed', app(GooglePostImageGenerationService::class)->uiStateFor($post));
    }

    public function test_a_second_click_cannot_start_a_concurrent_generation(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        $component = Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'language_code' => 'en',
                'title' => 'Double click protection',
                'suggested_post_text' => 'Protect against concurrent generations.',
                'post_type' => 'update',
            ]);

        $component->call('saveDraftAndGenerateImage');
        $component->call('saveDraftAndGenerateImage');

        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', 'google_post')
            ->get();

        $this->assertCount(1, $posts, 'A double click must not create a second draft.');
        $this->assertSame(
            1,
            GooglePostImageGeneration::query()->where('post_id', $posts->first()->id)->count(),
            'A double click must not queue two generations for the same draft.',
        );
    }

    public function test_the_inline_generation_path_is_gone_from_the_customer_action(): void
    {
        $source = (string) file_get_contents(base_path('app/Filament/Dashboard/Resources/GooglePosts/GooglePostResource.php'));

        $this->assertStringContainsString('GooglePostImageGenerationService::class)->startForPost', $source);
        $this->assertStringNotContainsString('runImageGeneration(Get $get, Set $set, ?LocationSeoSuggestion $record): void', $source);
        $this->assertStringNotContainsString('$verified = app(VerifiedGooglePostImageService::class)->prepare($post);', $source);
    }

    public function test_a_draft_without_canonical_metadata_uses_the_theme_first_prompt(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => 'Dental Clinic',
            'synced_at' => now(),
        ]);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
            'title' => 'Back-to-school dental check-ups',
            'suggested_post_text' => 'A calm reminder about routine dental prevention.',
            /* Canonical theme already known: no theme provider call is needed. */
            'metadata' => [
                'manager' => [
                    'image' => [
                        'category_context' => 'dental wellness / oral care',
                        'primary_post_theme' => 'a parent and child brushing teeth together at home',
                    ],
                ],
            ],
        ]);

        $request = app(GooglePostImageGenerationService::class)->startForPost($post, $user->id);

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png(1024, 1024))]],
            ]),
        ]);

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );

        $post->refresh();

        $this->assertSame(GooglePostImageGeneration::STATUS_READY, $request->refresh()->status);
        $this->assertSame(
            'STEP20M3_THEME_FIRST',
            data_get($post->metadata, 'manager.image.image_strategy'),
        );
        $this->assertSame(
            'a parent and child brushing teeth together at home',
            data_get($post->metadata, 'manager.image.primary_post_theme'),
        );

        /* The provider received the canonical theme-first prompt, not the family lexicon fallback. */
        Http::assertSent(function ($httpRequest): bool {
            $body = (string) $httpRequest->body();

            return str_contains($body, 'The MAIN subject or visible action of the photograph must clearly represent')
                && str_contains($body, 'a parent and child brushing teeth together at home')
                && ! str_contains($body, 'FICTIONAL BUSINESS-GENERIC');
        });
    }

    public function test_a_post_with_no_text_and_no_source_never_spends_a_generation(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => 'Dental Clinic',
            'synced_at' => now(),
        ]);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
            'title' => '',
            'summary' => '',
            'suggested_post_text' => null,
            'post_source' => null,
            'post_source_record_id' => null,
        ]);

        $request = app(GooglePostImageGenerationService::class)->startForPost($post, $user->id);

        Http::fake();

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );

        $request->refresh();

        $this->assertSame(GooglePostImageGeneration::STATUS_FAILED, $request->status);
        $this->assertSame(GooglePostImageGeneration::FAILURE_PERMANENT, $request->failure_category);
        Http::assertNothingSent();
    }

    public function test_the_generation_job_runs_on_supervisor_that_outlives_the_provider(): void
    {
        config()->set('queue.default', 'redis');

        $job = new GenerateGooglePostImageJob(1);
        $supervisor = config('horizon.defaults.supervisor-intelligence');

        $this->assertSame('redis-intelligence', $job->connection);
        $this->assertSame('google-post-image', $job->queue);
        $this->assertContains('google-post-image', $supervisor['queue']);
        /* Timeout chain: job < supervisor < connection retry_after. */
        $this->assertGreaterThan($job->timeout, $supervisor['timeout']);
        $this->assertGreaterThan($supervisor['timeout'], (int) config('queue.connections.redis-intelligence.retry_after'));
        /* The default supervisor is far too short for a multi-minute provider call. */
        $this->assertLessThan($job->timeout, (int) config('horizon.defaults.supervisor-1.timeout'));
    }

    public function test_a_stuck_generation_leaves_the_loading_state_instead_of_hanging_forever(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
        ]);

        $service = app(GooglePostImageGenerationService::class);
        $service->startForPost($post, $user->id);

        $this->assertSame('queued', $service->uiStateFor($post));

        GooglePostImageGeneration::query()
            ->where('post_id', $post->id)
            ->update([
                'status' => GooglePostImageGeneration::STATUS_GENERATING,
                'requested_at' => now()->subSeconds(GooglePostImageGenerationService::STALE_AFTER_SECONDS + 60),
                'started_at' => now()->subSeconds(GooglePostImageGenerationService::STALE_AFTER_SECONDS + 60),
            ]);

        $this->assertSame('failed', $service->uiStateFor($post->refresh()));
    }

    public function test_a_regenerated_image_reaches_the_editor_without_a_manual_reload(): void
    {
        Queue::fake();
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
            'generated_image_path' => 'google-posts/2026/09/20/old-image.png',
            'post_image_url' => '/storage/google-posts/2026/09/20/old-image.png',
        ]);

        $this->actingAs($user);
        $this->dashboardTenant($tenant);

        $editor = Livewire::test(EditGooglePost::class, ['record' => $post->id]);
        $this->assertSame('google-posts/2026/09/20/old-image.png', $editor->get('data.generated_image_path'));

        $service = app(GooglePostImageGenerationService::class);
        $request = $service->startForPost($post, $user->id);

        $this->assertSame('queued', $service->uiStateFor($post));

        /* The job finished and replaced the image while the editor stayed open. */
        $request->forceFill([
            'status' => GooglePostImageGeneration::STATUS_READY,
            'completed_at' => now(),
            'generated_image_path' => 'google-posts/2026/09/20/new-image.png',
        ])->save();
        $post->forceFill([
            'generated_image_path' => 'google-posts/2026/09/20/new-image.png',
            'post_image_url' => '/storage/google-posts/2026/09/20/new-image.png',
        ])->save();

        $this->assertSame('ready', $service->uiStateFor($post->refresh()));

        $editor->call('refreshGooglePostImageGeneration')
            ->assertSet('data.generated_image_path', 'google-posts/2026/09/20/new-image.png');
    }

    // ── helpers ──────────────────────────────────────────────

    private function runGenerationFor(LocationSeoSuggestion $post): void
    {
        $request = app(GooglePostImageGenerationService::class)->currentFor($post);
        $this->assertNotNull($request);

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png(1024, 1024))]],
            ]),
        ]);

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ])];
    }

    private function location(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function dashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function png(int $w, int $h): string
    {
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, imagecolorallocate($image, 160, 180, 220));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
