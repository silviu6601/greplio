<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioStep20M3ThemeFirstExperimentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Step 20M.3 — Theme-First Photographic Hierarchy.
 */
class GreplioThemeFirstExperimentStep20M3Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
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

    public function test_image_prompt_uses_theme_first_hierarchy_and_keeps_category_secondary(): void
    {
        $service = app(GreplioStep20M3ThemeFirstExperimentService::class);
        $template = GreplioStep20M3ThemeFirstExperimentService::IMAGE_PROMPT_TEMPLATE;
        $this->assertStringContainsString('MAIN subject or visible action of the photograph must clearly represent', $template);
        $this->assertStringContainsString('Use the CATEGORY CONTEXT only as subtle supporting context', $template);
        $this->assertStringContainsString('customer/consumer side', $template);
        foreach (['semantic kernel', 'motif', 'palette', 'visual dna', 'abstraction', 'visual hook', 'season'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, mb_strtolower($template));
        }

        $prompt = $service->compileImagePrompt('hospitality / nightlife', 'planning a celebration');
        $this->assertStringContainsString('hospitality / nightlife', $prompt);
        $this->assertStringContainsString('planning a celebration', $prompt);
        $this->assertStringContainsString('MAIN subject or visible action', $prompt);
        $this->assertStringNotContainsString('{{CATEGORY_CONTEXT}}', $prompt);
        $this->assertStringNotContainsString('{{PRIMARY_POST_THEME}}', $prompt);
    }

    public function test_pipeline_reuses_provided_theme_without_text_calls_and_generates_one_image(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'At Rooftop Bars NYC, we help you plan your parties by providing great rooftop bar venues across New York City.', 'bar', 'en', $tenant);
        $post->forceFill(['generated_image_path' => 'google-posts/current/attached.png'])->save();

        $themes = [(int) $post->id => [
            'theme' => 'planning a celebration',
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-flash',
            'calls' => 1,
        ]];
        $summary = app(GreplioStep20M3ThemeFirstExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $tenant->id, $themes);

        $this->assertSame(0, $summary['counts']['theme_calls']);
        $this->assertSame(1, $summary['counts']['generated']);
        $this->assertSame(0, $summary['counts']['failed']);
        $requests = collect(Http::recorded());
        $this->assertSame(0, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());

        $theme = 'planning a celebration';
        $categoryContext = 'hospitality / nightlife';
        $imageRequest = $requests->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))[0];
        $payload = $imageRequest->data();
        $expectedPrompt = app(GreplioStep20M3ThemeFirstExperimentService::class)->compileImagePrompt($categoryContext, $theme);
        $this->assertSame($expectedPrompt, $payload['prompt']);
        $this->assertSame('gpt-image-2', $payload['model']);
        $this->assertSame('high', $payload['quality']);
        $this->assertSame('1024x1024', $payload['size']);
        $this->assertSame(1, $payload['n']);
        $this->assertStringNotContainsString('Rooftop Bars NYC', $payload['prompt']);
        $this->assertStringNotContainsString('New York', $payload['prompt']);
        $this->assertStringNotContainsString('we help you plan your parties', $payload['prompt']);

        $manifest = json_decode((string) Storage::disk('local')->get('greplio/review/step20m3/current/manifest.json'), true);
        $this->assertCount(1, $manifest['records']);
        $record = $manifest['records'][0];
        $this->assertSame('STEP20M3_THEME_FIRST_V1', $record['prompt_version']);
        $this->assertSame($categoryContext, $record['category_context']);
        $this->assertSame($theme, $record['primary_post_theme']);
        $this->assertSame('step20m2_current_manifest', $record['theme_source']);
        $this->assertSame(0, $record['theme_calls']);
        $this->assertSame(1, $record['attempts']);
        $this->assertNotNull($record['image_sha256']);

        $post->refresh();
        $this->assertSame('google-posts/current/attached.png', $post->generated_image_path);
    }

    public function test_pipeline_can_still_extract_theme_through_normal_service_path(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('planning a celebration')),
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'At Rooftop Bars NYC, we help you plan your parties by providing great rooftop bar venues across New York City.', 'bar', 'en', $tenant);

        $summary = app(GreplioStep20M3ThemeFirstExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $tenant->id, []);

        $this->assertSame(1, $summary['counts']['theme_calls']);
        $this->assertSame(1, $summary['counts']['generated']);
        $requests = collect(Http::recorded());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());
    }

    public function test_image_generation_failure_never_retries(): void
    {
        $generator = $this->mock(GooglePostImageGenerator::class);
        $generator->shouldReceive('generateWithPrompt')->once()->andThrow(new RuntimeException('openai_image_500'));

        [, , $post] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru răbdare și feedback la restaurant.', 'restaurant', 'ro');
        $themes = [(int) $post->id => [
            'theme' => 'patience during busy periods',
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-flash',
            'calls' => 0,
        ]];
        Http::fake();
        $summary = app(GreplioStep20M3ThemeFirstExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $post->tenant_id, $themes);

        $this->assertSame(0, $summary['counts']['theme_calls']);
        $this->assertSame(0, $summary['counts']['generated']);
        $this->assertSame(1, $summary['counts']['failed']);
        $this->assertStringContainsString('image_provider:', (string) $summary['results'][0]['reason']);
        $this->assertNull($summary['manifest_path']);
        $post->refresh();
        $this->assertNull($post->generated_image_path);
    }

    public function test_cross_tenant_posts_are_never_processed(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = Tenant::factory()->create();
        [, , $postB] = $this->postFor('Dental Clinic Demo Postify', 'Informații despre îngrijirea dentară și vizită.', 'dental_clinic', 'ro', $tenantB);
        Http::fake();

        $summary = app(GreplioStep20M3ThemeFirstExperimentService::class)
            ->runForPostIds([(int) $postB->id], false, (int) $tenantA->id, []);

        $this->assertSame(1, $summary['counts']['skipped']);
        $this->assertSame('skipped', $summary['results'][0]['status']);
        $this->assertSame('cross_tenant_skipped', $summary['results'][0]['reason']);
        Http::assertNothingSent();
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
