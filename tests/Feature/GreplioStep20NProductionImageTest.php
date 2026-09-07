<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\GreplioCanonicalM3PostImageService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Step 20N — canonical M.3 production image strategy.
 */
class GreplioStep20NProductionImageTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks', []);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-flash',
        ]);
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_image_quality', 'high');
        config()->set('services.greplio.google_post_image_output_format', 'png');
    }

    public function test_canonical_service_generates_and_attaches_m3_image_with_provenance(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('planning a celebration')),
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'At Rooftop Bars NYC, we help you plan your parties across New York City.', 'bar', 'en', $tenant);

        $result = app(GreplioCanonicalM3PostImageService::class)->prepare($post, $tenant);

        $this->assertSame('ready', $result['status']);
        $this->assertSame('STEP20M3_THEME_FIRST', $result['image_strategy']);
        $this->assertSame('hospitality / nightlife', $result['category_context']);
        $this->assertSame('planning a celebration', $result['primary_post_theme']);
        $this->assertSame(1, $result['attempts']);
        $this->assertSame('HUMAN_REVIEW', $result['pixel_gate']);
        $this->assertNotNull($result['image_path']);

        $post->refresh();
        $this->assertNotNull($post->generated_image_path);
        $this->assertNotNull($post->post_image_url);
        $image = data_get($post->metadata, 'manager.image');
        $this->assertSame('STEP20M3_THEME_FIRST', $image['image_strategy']);
        $this->assertSame('planning a celebration', $image['primary_post_theme']);
        $this->assertSame('hospitality / nightlife', $image['category_context']);
        $this->assertSame('HUMAN_REVIEW', $image['pixel_gate']);
        $requests = collect(Http::recorded());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());
    }

    public function test_real_media_priority_skips_ai_generation(): void
    {
        Http::fake();
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'Informații despre îngrijirea dentară.', 'dental_clinic', 'ro', $tenant);
        $post->forceFill(['post_image_url' => 'https://example.test/real.jpg', 'generated_image_path' => null])->save();

        $result = app(GreplioCanonicalM3PostImageService::class)->prepare($post, $tenant);

        $this->assertSame('real_media', $result['status']);
        $this->assertSame('customer_real_media_present', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_generator_default_uses_canonical_prompt_when_metadata_has_theme(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('La Umbreluțe', 'La La Umbreluțe, în Iași, feedbackul ne ajută să fim mai buni.', 'bar', 'ro', $tenant);
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $metadata['manager']['image'] = [
            'image_strategy' => 'STEP20M3_THEME_FIRST',
            'category_context' => 'hospitality / nightlife',
            'primary_post_theme' => 'appreciating customer feedback',
        ];
        $post->forceFill(['metadata' => $metadata])->save();

        app(GooglePostImageGenerator::class)->generate($post);

        Http::assertSent(function ($request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return str_contains($prompt, 'MAIN subject or visible action')
                && str_contains($prompt, 'appreciating customer feedback')
                && str_contains($prompt, 'hospitality / nightlife')
                && str_contains($prompt, 'customer/consumer side')
                && ! str_contains($prompt, 'La Umbreluțe')
                && ! str_contains($prompt, 'Iași');
        });
    }

    public function test_canonical_prompt_never_references_retired_visual_systems(): void
    {
        $prompt = app(GreplioCanonicalM3PostImageService::class)->compileImagePrompt('dental wellness / oral care', 'planning dental care');
        foreach (['semantic kernel', 'motif', 'palette', 'visual dna', 'abstraction', 'visual hook', 'season', 'hourglass', 'calendar'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, mb_strtolower($prompt));
        }
        $this->assertStringContainsString('MAIN subject or visible action', $prompt);
        $this->assertStringContainsString('rating stars', $prompt);
        $this->assertStringContainsString('review interfaces', $prompt);
        $this->assertStringContainsString('prominent hero subject', $prompt);
        $this->assertStringContainsString('customer/consumer side', $prompt);
    }

    public function test_regeneration_uses_canonical_metadata_and_preserves_previous_image(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru feedback la restaurant.', 'restaurant', 'ro', $tenant);
        $post->forceFill([
            'generated_image_path' => 'google-posts/2026/09/07/previous.png',
            'post_image_url' => 'https://dev.greplio.com/storage/google-posts/2026/09/07/previous.png',
        ])->save();
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $metadata['manager']['image'] = [
            'image_strategy' => 'STEP20M3_THEME_FIRST',
            'category' => 'restaurant',
            'category_context' => 'restaurant hospitality',
            'primary_post_theme' => 'appreciating customer feedback',
        ];
        $post->forceFill(['metadata' => $metadata])->save();

        $result = app(GreplioCanonicalM3PostImageService::class)->regenerate($post, $tenant);

        $this->assertSame('ready', $result['status']);
        $this->assertSame(1, $result['attempts']);
        $this->assertSame('google-posts/2026/09/07/previous.png', $result['previous_image_path']);
        $post->refresh();
        $this->assertNotSame('google-posts/2026/09/07/previous.png', $post->generated_image_path);
        $image = data_get($post->metadata, 'manager.image');
        $this->assertSame('google-posts/2026/09/07/previous.png', $image['previous_image_path']);
        $corrections = (array) ($post->metadata['step20n_real_m3_production_run.corrections'] ?? []);
        $this->assertCount(1, $corrections);
        $requests = collect(Http::recorded());
        $this->assertSame(0, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: LocationSeoSuggestion}
     */
    private function postFor(string $name, string $text, string $category = 'generic', string $language = 'en', ?Tenant $tenant = null): array
    {
        $tenant = $tenant ?? $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'status' => 'active',
            'country' => $language === 'ro' ? 'RO' : 'US',
            'city' => $language === 'ro' ? 'Iași' : 'New York',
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
            'language_code' => $language,
            'title' => $name.' post',
            'summary' => $text,
            'suggested_post_text' => $text,
            'post_source_record_id' => 999999,
        ]);

        return [$tenant, $location, $post];
    }

    /**
     * @return array<string, mixed>
     */
    private function textResponse(string $text): array
    {
        return [
            'id' => 'resp_test',
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => $text,
                ]],
            ]],
            'usage' => [
                'input_tokens' => 10,
                'output_tokens' => 5,
            ],
        ];
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(64, 64);
        imagefill($im, 0, 0, imagecolorallocate($im, 190, 210, 235));
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }
}
