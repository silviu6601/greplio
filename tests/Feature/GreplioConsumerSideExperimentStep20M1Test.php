<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioStep20M1ConsumerSideExperimentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Step 20M.1 — Consumer-Side Perspective Final Refinement.
 */
class GreplioConsumerSideExperimentStep20M1Test extends FeatureTest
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

    public function test_image_prompt_adds_consumer_side_principle_and_still_receives_only_category_and_theme(): void
    {
        $service = app(GreplioStep20M1ConsumerSideExperimentService::class);
        $template = GreplioStep20M1ConsumerSideExperimentService::IMAGE_PROMPT_TEMPLATE;
        $this->assertStringContainsString(
            'prefer the customer/consumer side of the topic rather than the provider\'s',
            $template,
        );
        foreach (['semantic kernel', 'motif', 'palette', 'visual dna', 'abstraction', 'visual hook', 'season'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, mb_strtolower($template));
        }

        $prompt = $service->compileImagePrompt('dental wellness / oral care', 'requesting dental care details before scheduling a visit');
        $this->assertStringContainsString('dental wellness / oral care', $prompt);
        $this->assertStringContainsString('requesting dental care details before scheduling a visit', $prompt);
        $this->assertStringContainsString('customer/consumer side', $prompt);
        $this->assertStringNotContainsString('{{CATEGORY_CONTEXT}}', $prompt);
        $this->assertStringNotContainsString('{{POST_THEME}}', $prompt);
    }

    public function test_pipeline_generates_one_image_from_consumer_side_prompt_and_never_attaches(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('requesting dental care details before scheduling a visit')),
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('Dental Clinic Demo Postify', 'La Dental Clinic Demo Postify din Iași, puteți solicita informații despre îngrijirea dentară și despre cum decurge o vizită.', 'dental_clinic', 'ro', $tenant);
        $post->forceFill(['generated_image_path' => 'google-posts/current/attached.png'])->save();

        $summary = app(GreplioStep20M1ConsumerSideExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $tenant->id);

        $this->assertSame(1, $summary['counts']['theme_calls']);
        $this->assertSame(1, $summary['counts']['generated']);
        $this->assertSame(0, $summary['counts']['failed']);
        $requests = collect(Http::recorded());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());

        $theme = 'requesting dental care details before scheduling a visit';
        $categoryContext = 'dental wellness / oral care';
        $imageRequest = $requests->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))[0];
        $payload = $imageRequest->data();
        $expectedPrompt = app(GreplioStep20M1ConsumerSideExperimentService::class)->compileImagePrompt($categoryContext, $theme);
        $this->assertSame($expectedPrompt, $payload['prompt']);
        $this->assertSame('gpt-image-2', $payload['model']);
        $this->assertSame('high', $payload['quality']);
        $this->assertSame('1024x1024', $payload['size']);
        $this->assertSame(1, $payload['n']);
        $this->assertStringContainsString('customer/consumer side', $payload['prompt']);
        $this->assertStringNotContainsString('Dental Clinic Demo Postify', $payload['prompt']);
        $this->assertStringNotContainsString('Iași', $payload['prompt']);
        $this->assertStringNotContainsString('puteți solicita informații', $payload['prompt']);

        $manifest = json_decode((string) Storage::disk('local')->get('greplio/review/step20m1/current/manifest.json'), true);
        $this->assertCount(1, $manifest['records']);
        $record = $manifest['records'][0];
        $this->assertSame('STEP20M1_CONSUMER_SIDE_V1', $record['prompt_version']);
        $this->assertSame('dental_clinic', $record['business_category']);
        $this->assertSame($categoryContext, $record['category_context']);
        $this->assertSame($theme, $record['post_theme']);
        $this->assertSame(1, $record['theme_calls']);
        $this->assertSame(1, $record['attempts']);
        $this->assertNotNull($record['image_sha256']);

        $post->refresh();
        $this->assertSame('google-posts/current/attached.png', $post->generated_image_path);
    }

    public function test_image_generation_failure_never_retries(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('customer patience and feedback appreciated')),
        ]);
        $generator = $this->mock(GooglePostImageGenerator::class);
        $generator->shouldReceive('generateWithPrompt')->once()->andThrow(new RuntimeException('openai_image_500'));

        [, , $post] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru răbdare și feedback la restaurant.', 'restaurant', 'ro');
        $summary = app(GreplioStep20M1ConsumerSideExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $post->tenant_id);

        $this->assertSame(1, $summary['counts']['theme_calls']);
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
        [, , $postB] = $this->postFor('La Umbreluțe', 'Atmosfera și serviciul sunt apreciate, iar feedbackul ne ajută să fim mai buni.', 'bar', 'ro', $tenantB);
        Http::fake();

        $summary = app(GreplioStep20M1ConsumerSideExperimentService::class)
            ->runForPostIds([(int) $postB->id], false, (int) $tenantA->id);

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
