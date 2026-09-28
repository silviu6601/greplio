<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GoogleContentManagerImagePreparationService;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use App\Services\Greplio\GooglePostImageGenerator;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Step 20C correction: gpt-image-2 is the canonical configurable default and
 * no silent fallback to gpt-image-1 exists anywhere in the generation path.
 * All provider calls are mocked; the real controlled pilot is executed
 * separately and never inside the test suite.
 */
class GreplioGptImage2DefaultStep20CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('cache.default', 'array');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_image_quality', 'medium');
        config()->set('services.greplio.google_post_image_output_format', 'png');
        config()->set('services.greplio.google_post_ai_max_attempts', 2);
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
    }

    public function test_canonical_default_is_gpt_image_2(): void
    {
        $config = (string) file_get_contents(config_path('services.php'));
        $this->assertStringContainsString("'google_post_image_model' => env('GREPLIO_GOOGLE_POST_IMAGE_MODEL', 'gpt-image-2')", $config);

        $envExample = (string) file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString('GREPLIO_GOOGLE_POST_IMAGE_MODEL=gpt-image-2', $envExample);

        $this->assertSame('gpt-image-2', config('services.greplio.google_post_image_model'));
        $this->assertSame('gpt-image-2', config('services.greplio.google_post_image_model', 'gpt-image-2'));
    }

    public function test_explicit_config_override_is_respected_without_silent_fallback(): void
    {
        config()->set('services.greplio.google_post_image_model', 'gpt-image-test');
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, 'Teeth whitening smile refresh');

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->imageBytes(1024, 1024))]],
            ]),
        ]);

        app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'openai.test/v1/images')) {
                return false;
            }

            return ($request->data()['model'] ?? null) === 'gpt-image-test';
        });
        Http::assertNotSent(function ($request): bool {
            return in_array(($request->data()['model'] ?? null), ['gpt-image-1', 'gpt-image-2'], true);
        });
    }

    public function test_server_error_retry_never_switches_to_gpt_image_1(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, 'Professional teeth cleaning');

        Http::fake([
            'openai.test/v1/images/*' => Http::response(['error' => ['code' => 'server_error']], 500),
        ]);

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('failed', $result['status']);
        Http::assertSentCount(2);
        Http::assertSent(function ($request): bool {
            return ($request->data()['model'] ?? null) === 'gpt-image-2';
        });
        Http::assertNotSent(function ($request): bool {
            return ($request->data()['model'] ?? null) === 'gpt-image-1';
        });
    }

    public function test_bad_request_failure_does_not_retry_and_never_switches_model(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, 'Dental implants consultation');

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'error' => ['code' => 'model_not_found', 'message' => 'Unknown model'],
            ], 400),
        ]);

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('failed', $result['status']);
        Http::assertSentCount(1);
        Http::assertNotSent(function ($request): bool {
            return ($request->data()['model'] ?? null) === 'gpt-image-1';
        });
    }

    public function test_content_manager_generation_records_gpt_image_2(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, 'A brighter natural smile with professional teeth whitening.');

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->imageBytes(1024, 1024))]],
            ]),
        ]);

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('prepared', $result['status']);
        Http::assertSent(function ($request): bool {
            return ($request->data()['model'] ?? null) === 'gpt-image-2';
        });
        $post->refresh();
        $this->assertSame('ai_generated', $post->metadata['manager']['image']['image_source']);
        $this->assertSame('gpt-image-2', $post->metadata['manager']['image']['image_model']);
        $this->assertSame('openai', $post->metadata['manager']['image']['image_provider']);
        $this->assertArrayHasKey('image_context_fingerprint', $post->metadata['manager']['image']);
    }

    public function test_manual_google_post_generation_uses_gpt_image_2(): void
    {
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
                'suggested_post_text' => 'Natural smile refresh.',
                'language_code' => 'en',
            ])
            ->callFormComponentAction('photo::data::section', 'generateImage')
            ->assertHasNoFormErrors();

        Http::assertSent(function ($request): bool {
            return ($request->data()['model'] ?? null) === 'gpt-image-2';
        });

        // Async generation writes the finished image path on the persisted post
        // (the queue runs inline in tests).
        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertStringEndsWith('.png', (string) ($post->generated_image_path ?? $post->post_image_url));
    }

    public function test_generate_another_uses_gpt_image_2_and_preserves_previous_image(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Storage::disk('public')->put('google-posts/old/legacy.png', $this->imageBytes(64, 64));

        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->imageBytes(1024, 1024))]],
            ]),
        ]);

        Livewire::test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'post_type' => 'update',
                'suggested_post_text' => 'Winter checkup reminder.',
                'language_code' => 'en',
                'generated_image_path' => 'google-posts/old/legacy.png',
                'image_source_key' => 'ai_generated',
            ])
            ->callFormComponentAction('photo::data::section', 'regenerateImage')
            ->assertHasNoFormErrors();

        Http::assertSent(function ($request): bool {
            return ($request->data()['model'] ?? null) === 'gpt-image-2';
        });
        Http::assertNotSent(function ($request): bool {
            return ($request->data()['model'] ?? null) === 'gpt-image-1';
        });
        $this->assertTrue(Storage::disk('public')->exists('google-posts/old/legacy.png'));

        $post = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertNotSame('google-posts/old/legacy.png', (string) ($post->generated_image_path ?? ''));
    }

    public function test_legacy_gpt_image_1_provenance_preserved_and_never_regenerated(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, 'Seasonal dental checkup');
        $post->forceFill([
            'generated_image_path' => 'google-posts/legacy/2025/gpt-image-1.png',
            'post_image_url' => 'http://localhost/storage/google-posts/legacy/2025/gpt-image-1.png',
            'metadata' => [
                'manager' => [
                    'prepared_by' => 'greplio_content_manager',
                    'image' => [
                        'image_source' => 'ai_generated',
                        'image_model' => 'gpt-image-1',
                        'image_provider' => 'openai',
                        'image_context_fingerprint' => 'legacy-fingerprint',
                        'image_context_status' => 'CURRENT',
                        'prepared_at' => '2025-01-01 00:00:00',
                    ],
                ],
            ],
        ])->save();

        $generator = new class extends GooglePostImageGenerator
        {
            public int $calls = 0;

            public function generate(LocationSeoSuggestion $post, ?string $visualDirection = null): array
            {
                $this->calls++;

                return [
                    'path' => 'google-posts/test.png',
                    'url' => 'http://localhost/storage/google-posts/test.png',
                    'prompt' => 'unused',
                ];
            }
        };
        app()->instance(GooglePostImageGenerator::class, $generator);

        $result = app(GoogleContentManagerImagePreparationService::class)->prepareImageForPost($post);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('image_already_exists', $result['reason']);
        $this->assertSame(0, $generator->calls);
        $post->refresh();
        $this->assertSame('gpt-image-1', $post->metadata['manager']['image']['image_model']);
        $this->assertSame('gpt-image-1.png', basename((string) $post->generated_image_path));
    }

    public function test_model_participates_in_image_context_fingerprint(): void
    {
        [$tenant, $location] = $this->tenantWithDentalLocation();
        $post = $this->managerDraft($tenant, $location, 'Teeth whitening smile refresh');
        $visual = app(GoogleContentManagerVisualServices::class);
        $profile = $visual->businessProfile($tenant);
        $policy = $visual->verticalPolicy('Dentist');
        $override = $visual->locationOverride($location);

        $first = $visual->fingerprint($post, $tenant, $profile, $override, $policy, 'Dentist');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-test');
        $second = $visual->fingerprint($post, $tenant, $profile, $override, $policy, 'Dentist');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
        $third = $visual->fingerprint($post, $tenant, $profile, $override, $policy, 'Dentist');

        $this->assertNotSame($first, $second);
        $this->assertSame($first, $third);
    }

    public function test_canonical_generator_class_is_still_the_single_image_generator(): void
    {
        $generator = app(GooglePostImageGenerator::class);
        $this->assertInstanceOf(GooglePostImageGenerator::class, $generator);
        $this->assertFileExists(app_path('Services/Greplio/GooglePostImageGenerator.php'));
        $this->assertFileDoesNotExist(app_path('Services/Greplio/GooglePostImage2Generator.php'));
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantWithDentalLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => 'Dentist',
        ]);

        return [$tenant, $location];
    }

    private function managerDraft(Tenant $tenant, Location $location, string $text): LocationSeoSuggestion
    {
        $post = LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'medium',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => 'Test dental post',
            'summary' => $text,
            'suggested_post_text' => $text,
            'post_source_record_id' => 999999,
            'metadata' => [
                'manager' => ['prepared_by' => 'greplio_content_manager'],
            ],
        ]);

        return $post->refresh();
    }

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
}
