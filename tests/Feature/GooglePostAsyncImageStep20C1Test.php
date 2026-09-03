<?php

namespace Tests\Feature;

use App\Jobs\Greplio\GenerateGooglePostImageJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\GooglePostImageGeneration;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\VerifiedGooglePostImageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Step 20C.1 async image generation: queue semantics, late-result protection,
 * customer authority, location resolution and idempotence.
 */
class GooglePostAsyncImageStep20C1Test extends FeatureTest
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
    }

    public function test_start_queues_job_and_returns_without_provider_call(): void
    {
        Queue::fake();
        [$tenant, $location, $post] = $this->dentalPost();

        $request = app(GooglePostImageGenerationService::class)->startForPost($post, 1);

        $this->assertSame(GooglePostImageGeneration::STATUS_QUEUED, $request->status);
        Queue::assertPushed(GenerateGooglePostImageJob::class);
        Http::assertNothingSent();
    }

    public function test_job_generates_and_attaches_ready_image(): void
    {
        Queue::fake();
        [$tenant, $location, $post] = $this->dentalPost();
        $request = app(GooglePostImageGenerationService::class)->startForPost($post, 1);
        $this->fakeImageProvider();

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );

        $request->refresh();
        $post->refresh();
        $this->assertSame(GooglePostImageGeneration::STATUS_READY, $request->status);
        $this->assertNotNull($post->generated_image_path);
        $this->assertSame('ai_generated', data_get($post->metadata, 'manager.image.image_source'));
    }

    public function test_customer_override_blocks_provider_call_and_supersedes(): void
    {
        Queue::fake();
        [$tenant, $location, $post] = $this->dentalPost();
        $service = app(GooglePostImageGenerationService::class);
        $request = $service->startForPost($post, 1);
        $this->markCustomerImage($post);
        $service->markCustomerOverride($post);
        $this->fakeImageProvider();

        (new GenerateGooglePostImageJob($request->id))->handle($service, app(VerifiedGooglePostImageService::class));

        Http::assertNothingSent();
        $this->assertSame(GooglePostImageGeneration::STATUS_SUPERSEDED, $request->refresh()->status);
    }

    public function test_second_generation_supersedes_first_and_only_current_attaches(): void
    {
        Queue::fake();
        [$tenant, $location, $post] = $this->dentalPost();
        $service = app(GooglePostImageGenerationService::class);
        $first = $service->startForPost($post, 1);
        $second = $service->startForPost($post, 1);
        $this->assertSame(GooglePostImageGeneration::STATUS_SUPERSEDED, $first->refresh()->status);
        $this->assertSame(GooglePostImageGeneration::STATUS_QUEUED, $second->status);

        $this->fakeImageProvider();
        (new GenerateGooglePostImageJob($first->id))->handle($service, app(VerifiedGooglePostImageService::class));
        Http::assertNothingSent(); // superseded request must not call provider
    }

    public function test_double_click_keeps_single_active_request(): void
    {
        Queue::fake();
        [$tenant, $location, $post] = $this->dentalPost();
        $service = app(GooglePostImageGenerationService::class);
        $service->startForPost($post, 1);
        $service->startForPost($post, 1);

        $active = $service->activeFor($post);
        $this->assertNotNull($active);
        $this->assertSame(1, GooglePostImageGeneration::query()
            ->where('post_id', $post->id)
            ->whereIn('status', [GooglePostImageGeneration::STATUS_QUEUED, GooglePostImageGeneration::STATUS_GENERATING])
            ->count());
    }

    public function test_run_twice_does_not_duplicate_provider_call(): void
    {
        Queue::fake();
        [$tenant, $location, $post] = $this->dentalPost();
        $request = app(GooglePostImageGenerationService::class)->startForPost($post, 1);
        $this->fakeImageProvider();
        $service = app(GooglePostImageGenerationService::class);
        $verified = app(VerifiedGooglePostImageService::class);
        (new GenerateGooglePostImageJob($request->id))->handle($service, $verified);
        Http::assertSentCount(1);
        (new GenerateGooglePostImageJob($request->id))->handle($service, $verified);
        Http::assertSentCount(1);
    }

    public function test_tenant_scope_mismatch_fails_request_without_provider_call(): void
    {
        [$tenantA, $locationA, $postA] = $this->dentalPost();
        $tenantB = $this->createTenant();
        $request = GooglePostImageGeneration::query()->create([
            'tenant_id' => $tenantB->id,
            'location_id' => $locationA->id,
            'post_id' => $postA->id,
            'request_token' => (string) Str::uuid(),
            'status' => GooglePostImageGeneration::STATUS_QUEUED,
            'requested_at' => now(),
        ]);
        $this->fakeImageProvider();

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );

        Http::assertNothingSent();
        $this->assertSame(GooglePostImageGeneration::STATUS_FAILED, $request->refresh()->status);
    }

    public function test_beraria_uses_authoritative_iasi_not_legacy_miami_city(): void
    {
        [$tenant, $location, $post] = $this->restaurantPost('Berăria Veche', 'Miami', 'IS', 'RO');
        DB::table('external_location_identities')->insert([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'place-1',
            'external_id_type' => 'place_id',
            'external_id_value' => 'place-1',
            'last_verified_at' => now(),
            'metadata' => json_encode([
                'address_components' => [
                    ['types' => ['locality'], 'long_name' => 'Iași', 'short_name' => 'Iași'],
                    ['types' => ['administrative_area_level_1'], 'long_name' => 'Județul Iași', 'short_name' => 'IS'],
                    ['types' => ['country'], 'long_name' => 'Romania', 'short_name' => 'RO'],
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $direction = app(GoogleContentManagerVisualServices::class)->visualDirection($post, $tenant);
        $lower = strtolower($direction);
        foreach (['miami', 'florida', 'coastal', 'tropical', 'south florida'] as $needle) {
            $this->assertStringNotContainsString($needle, $lower);
        }
        $context = app(GoogleContentManagerVisualServices::class)->contextFor($post, $tenant);
        $this->assertStringNotContainsString('warm-climate', strtolower((string) $context['location_mood']));
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: LocationSeoSuggestion}
     */
    private function dentalPost(): array
    {
        return $this->postFor('Demo Dental Practice', 'Dentist', 'Professional dental cleaning keeps your smile feeling fresh and healthy.');
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: LocationSeoSuggestion}
     */
    private function restaurantPost(string $name, string $city, string $state, string $country): array
    {
        return $this->postFor($name, 'Restaurant', 'Seasonal dining update for our guests.', $city, $state, $country);
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: LocationSeoSuggestion}
     */
    private function postFor(string $name, string $category, string $text, string $city = 'Miami', string $state = 'FL', string $country = 'US'): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => $city,
            'state' => $state,
            'country' => $country,
            'status' => 'active',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => $category,
        ]);
        $post = LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => 'Step 20C.1 fixture',
            'summary' => $text,
            'suggested_post_text' => $text,
            'post_source_record_id' => 999999,
        ]);

        return [$tenant, $location, $post];
    }

    private function markCustomerImage(LocationSeoSuggestion $post): void
    {
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $metadata['manager']['image'] = [
            'image_source' => 'customer_upload',
            'customer_override' => true,
        ];
        $post->forceFill(['metadata' => $metadata])->save();
    }

    private function fakeImageProvider(): void
    {
        Http::fake([
            'openai.test/v1/images/*' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png(1024, 1024))]],
            ]),
        ]);
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 160, 180, 220));
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }
}
