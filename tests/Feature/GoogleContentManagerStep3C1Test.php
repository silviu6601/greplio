<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\Providers\DeepSeekTextProvider;
use App\Services\Greplio\Ai\Providers\OpenAiTextProvider;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GenericVisualIntent;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleContentManagerImagePreparationService;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;

/**
 * Step 3C.1 — controlled Google post IMAGE preparation.
 *
 * Operates on existing manager-prepared drafts (post-based eligibility, NOT
 * content_needed). Reuses the existing OpenAI image pipeline; the manager
 * service never touches OpenAI transport, never calls DeepSeek, never uploads
 * to Bundle, never publishes. All provider calls are mocked.
 */
class GoogleContentManagerStep3C1Test extends FeatureTest
{
    private const PNG_1PX = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-test');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_image_quality', 'medium');
        config()->set('services.greplio.google_post_image_output_format', 'png');
        config()->set('services.greplio.google_post_ai_max_attempts', 2);
    }

    public function test_non_manager_post_is_excluded(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location, managerPrepared: false);

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('not_manager_prepared', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_manager_draft_without_image_is_eligible_and_prepares(): void
    {
        $this->fakeOpenAiImage('concept image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Iași']);
        $post = $this->postRow($tenant, $location);

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('prepared', $result['status']);
        $this->assertTrue($result['has_image']);
        $this->assertNotNull($post->refresh()->generated_image_path);
        Storage::disk('public')->assertExists((string) $post->generated_image_path);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/generations'));
    }

    public function test_image_already_exists_skips(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);
        $post->forceFill(['generated_image_path' => 'google-posts/existing.png'])->save();

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('image_already_exists', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_skip_causes_zero_ai_image_calls(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);
        $post->forceFill(['post_image_url' => 'https://example.test/img.png'])->save();

        $this->preparation()->prepareImageForPost($post);

        Http::assertNothingSent();
    }

    public function test_cancelled_or_locked_post_is_excluded(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);
        $post->forceFill(['publish_status' => BundleGooglePostPublisher::STATUS_ARCHIVED])->save();

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('status_not_draft', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_tenant_isolation(): void
    {
        Http::fake();

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $postB = $this->postRow($tenantB, $locationB);

        $result = $this->preparation()->prepareImagesForPosts($tenantA, [(int) $postB->id]);

        $this->assertSame(0, $result['eligible']);
        Http::assertNothingSent();
    }

    public function test_command_requires_explicit_tenant_scope(): void
    {
        Http::fake();

        $this->artisan('greplio:content-manager:prepare-images')
            ->expectsOutputToContain('Refusing to run without explicit tenant scope')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_command_post_scope_is_respected(): void
    {
        $this->fakeOpenAiImage('scoped image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);
        $other = $this->postRow($tenant, $location);

        $this->artisan('greplio:content-manager:prepare-images', [
            '--tenant-id' => $tenant->id,
            '--post-id' => $post->id,
        ])->assertSuccessful();

        $this->assertNotNull($post->refresh()->generated_image_path);
        $this->assertNull($other->refresh()->generated_image_path);
    }

    public function test_existing_google_post_image_generator_is_reused(): void
    {
        $this->fakeOpenAiImage('reuse image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/generations'));

        $constructor = (new ReflectionClass(GoogleContentManagerImagePreparationService::class))->getConstructor();
        $params = array_map(
            fn (\ReflectionParameter $parameter): ?string => $parameter->getType() instanceof \ReflectionNamedType
                ? $parameter->getType()->getName()
                : null,
            $constructor?->getParameters() ?? [],
        );
        $this->assertContains(GooglePostImageGenerator::class, $params);
    }

    public function test_manager_orchestration_has_no_direct_openai_transport(): void
    {
        $constructor = (new ReflectionClass(GoogleContentManagerImagePreparationService::class))->getConstructor();
        $params = array_map(
            fn (\ReflectionParameter $parameter): ?string => $parameter->getType() instanceof \ReflectionNamedType
                ? $parameter->getType()->getName()
                : null,
            $constructor?->getParameters() ?? [],
        );

        $this->assertNotContains(Http::class, $params);
        $this->assertNotContains(OpenAiTextProvider::class, $params);
        $this->assertNotContains(DeepSeekTextProvider::class, $params);
    }

    public function test_deepseek_is_not_called(): void
    {
        $this->fakeOpenAiImage('no deepseek image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'deepseek'));
    }

    public function test_trusted_source_context_is_supplied_without_literal_city(): void
    {
        $this->fakeOpenAiImage('context image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Jersey City']);
        $post = $this->postRow($tenant, $location, text: 'Rooftop evenings with city lights.');
        $this->candidateFor($location, 'Rooftop atmosphere topic', post: $post);

        $this->preparation()->prepareImageForPost($post);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return str_contains($prompt, 'GENERIC_VISUAL_INTENT')
                && str_contains($prompt, GenericVisualIntent::FIREWALL)
                && ! str_contains($prompt, 'Jersey City')
                && ! str_contains(strtolower($prompt), 'rooftop')
                && ! str_contains(strtolower($prompt), 'city lights');
        });
    }

    public function test_raw_review_and_customer_names_are_excluded(): void
    {
        $this->fakeOpenAiImage('private image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Iași']);
        $post = $this->postRow($tenant, $location, text: 'We value customer feedback.');
        $candidate = $this->candidateFor($location, 'Feedback topic', post: $post);
        $candidate->forceFill(['evidence' => [['source' => 'review_topics', 'detail' => 'John Doe private review text']]])->save();

        $this->preparation()->prepareImageForPost($post);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return ! str_contains($prompt, 'John Doe')
                && ! str_contains($prompt, 'private review text');
        });
    }

    public function test_visual_prompt_avoids_exact_premises_claims(): void
    {
        $this->fakeOpenAiImage('editorial image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return str_contains($prompt, 'GENERIC_VISUAL_INTENT')
                && str_contains($prompt, 'fictional, business-generic')
                && str_contains($prompt, 'readable text')
                && str_contains($prompt, 'signage')
                && ! str_contains($prompt, 'Rooftop Bars NYC');
        });
    }

    public function test_generated_typography_is_discouraged(): void
    {
        $this->fakeOpenAiImage('text-free image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return str_contains($prompt, 'readable text')
                && str_contains($prompt, 'signage')
                && str_contains($prompt, 'logo')
                && str_contains($prompt, 'no visual text or artifact noise')
                && str_contains($prompt, 'no exact real products');
        });
    }

    public function test_successful_image_attaches_via_existing_media_path(): void
    {
        $this->fakeOpenAiImage('attached image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        $post->refresh();
        $this->assertNotNull($post->generated_image_path);
        $this->assertNotNull($post->post_image_url);
        $this->assertNotNull($post->post_image_alt);
        Storage::disk('public')->assertExists((string) $post->generated_image_path);
    }

    public function test_same_post_remains_and_status_stays_draft(): void
    {
        $this->fakeOpenAiImage('draft image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);
        $postId = (int) $post->id;

        $this->preparation()->prepareImageForPost($post);

        $fresh = LocationSeoSuggestion::query()->find($postId);
        $this->assertSame($postId, (int) $fresh->id);
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $fresh->publish_status);
    }

    public function test_disconnected_location_can_prepare_local_image_but_not_publish(): void
    {
        $this->fakeOpenAiImage('local image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 0,
            'latest_post_at' => null,
            'synced_at' => now(),
        ]);
        $post = $this->postRow($tenant, $location);

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('prepared', $result['status']);
        $decisionService = app(GoogleContentManagerDecisionService::class);
        $decision = $decisionService->needsContent($location);
        $this->assertFalse($decision['can_publish_now']);
        $this->assertFalse($decisionService->hasVerifiedDestinationFor($location));
    }

    public function test_no_bundle_upload_and_no_google_publication(): void
    {
        $this->fakeOpenAiImage('write safe image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'bundle.social'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/api/v1/post'));
        $this->assertSame(BundleGooglePostPublisher::STATUS_DRAFT, $post->refresh()->publish_status);
    }

    public function test_idempotent_rerun_uses_zero_ai_calls_and_no_duplicate_media(): void
    {
        $this->fakeOpenAiImage('idempotent image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);
        $service = $this->preparation();

        $first = $service->prepareImageForPost($post);
        $second = $service->prepareImageForPost($post);

        $this->assertSame('prepared', $first['status']);
        $this->assertSame('blocked', $second['status']);
        $this->assertSame('image_already_exists', $second['reason']);
        Http::assertSentCount(1);
        $files = Storage::disk('public')->allFiles('google-posts');
        $this->assertCount(1, $files);
    }

    public function test_race_image_appearing_after_generation_skips_and_cleans_temp(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        Http::fake([
            'https://openai.test/v1/images/generations' => function (Request $request) use ($post) {
                // Simulate a concurrent image being attached while generating.
                $post->forceFill(['generated_image_path' => 'google-posts/concurrent.png'])->save();

                return Http::response([
                    'data' => [['b64_json' => self::PNG_1PX]],
                ]);
            },
        ]);

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('image_already_exists', $result['reason']);
        $files = Storage::disk('public')->allFiles('google-posts');
        $this->assertCount(0, $files);
    }

    public function test_provider_failure_is_safe_and_bounded(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::sequence()
                ->push(['error' => ['message' => 'temporary']], 500)
                ->push(['error' => ['message' => 'still failing']], 500),
        ]);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('image_provider', $result['reason']);
        Http::assertSentCount(2);
        $this->assertNull($post->refresh()->generated_image_path);
    }

    public function test_invalid_response_is_safe(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [],
            ]),
        ]);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $result = $this->preparation()->prepareImageForPost($post);

        $this->assertSame('failed', $result['status']);
        $this->assertNull($post->refresh()->generated_image_path);
    }

    public function test_no_ai_on_page_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->postRow($tenant, $location);

        $this->get(GooglePostResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_content_manager_wording_is_truthful_after_image(): void
    {
        $this->fakeOpenAiImage('truthful image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        $brief = app(GoogleContentManagerDecisionService::class)
            ->briefFor($tenant, $this->adminFor($tenant), [(int) $location->id]);
        $foundText = json_encode(array_column($brief['found'], 'text'), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Google post with an image is ready for review', $foundText);
        $this->assertStringNotContainsString('published', $foundText);
        $this->assertStringNotContainsString('scheduled', $foundText);
        $this->assertTrue($brief['prepared_posts'][0]['has_image']);
    }

    public function test_dashboard_has_no_duplicate_image_action(): void
    {
        $this->fakeOpenAiImage('dashboard image');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $post = $this->postRow($tenant, $location);

        $this->preparation()->prepareImageForPost($post);

        $dashboard = app(GreplioManagerBriefService::class)
            ->briefFor($tenant, $this->adminFor($tenant));
        $needsYouKeys = array_column($dashboard['needs_you'], 'key');

        $this->assertNotContains('image_review', $needsYouKeys);
        $this->assertNotContains('image_action', $needsYouKeys);
    }

    public function test_manual_image_generation_behavior_unchanged(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => self::PNG_1PX]],
            ]),
        ]);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Iași']);
        $post = $this->postRow($tenant, $location);

        // Manual flow calls generate() WITHOUT a visual direction.
        app(GooglePostImageGenerator::class)->generate($post);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return ! str_contains($prompt, 'Visual direction')
                && ! str_contains($prompt, 'Editorial/conceptual marketing artwork only');
        });
    }

    private function preparation(): GoogleContentManagerImagePreparationService
    {
        return app(GoogleContentManagerImagePreparationService::class);
    }

    private function fakeOpenAiImage(string $concept): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => self::PNG_1PX]],
            ]),
        ]);
    }

    private function postRow(Tenant $tenant, Location $location, bool $managerPrepared = true, string $text = 'A grounded Google post draft.'): LocationSeoSuggestion
    {
        $candidate = $this->candidateFor($location, 'Candidate topic');
        $metadata = $managerPrepared
            ? [
                'manager' => [
                    'prepared_by' => 'greplio_content_manager',
                    'manager_step' => 'content',
                    'prompt_version' => 'content-manager-v1',
                    'decision_reason' => 'cadence_stale',
                    'candidate_type' => 'google_post',
                    'candidate_id' => (int) $candidate->id,
                    'language' => 'en',
                    'prepared_at' => now()->toDateTimeString(),
                ],
            ]
            : ['manual' => true];

        return LocationSeoSuggestion::create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'title' => 'Manager prepared post',
            'summary' => 'Manager prepared post summary',
            'suggested_post_text' => $text,
            'post_source' => 'profile_opportunity',
            'post_source_record_id' => (int) $candidate->id,
            'post_type' => 'update',
            'language_code' => 'en',
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
            'generated_at' => now(),
            'metadata' => $metadata,
        ]);
    }

    private function candidateFor(Location $location, string $title, ?LocationSeoSuggestion $post = null): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'priority' => 'medium',
            'title' => $title,
            'suggested_post_text' => 'Draft copy from the curated suggestion.',
            'generated_at' => now(),
            'evidence' => [
                ['source' => 'business_profile', 'detail' => 'The business is listed locally.'],
                ['source' => 'review_topics', 'detail' => 'Positive themes from reviews.'],
            ],
            'reason' => 'Grounded reason for the suggestion.',
        ]);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
