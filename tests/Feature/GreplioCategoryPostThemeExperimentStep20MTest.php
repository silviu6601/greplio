<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioPostCategoryContextService;
use App\Services\Greplio\VisualSynthesis\GreplioPostThemeGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioStep20MCategoryPostThemeExperimentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Step 20M — Category + Post Theme Photo Experiment V1.
 */
class GreplioCategoryPostThemeExperimentStep20MTest extends FeatureTest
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

    public function test_category_context_normalizer_maps_canonical_categories_to_broad_visual_categories(): void
    {
        $service = app(GreplioPostCategoryContextService::class);

        $this->assertSame('hospitality / nightlife', $service->normalize('bar'));
        $this->assertSame('lounge / hospitality', $service->normalize('Lounge bar'));
        $this->assertSame('restaurant hospitality', $service->normalize('restaurant'));
        $this->assertSame('dental wellness / oral care', $service->normalize('dental_clinic'));
        $this->assertSame('hospitality', $service->normalize('unknown category'));
        $this->assertSame('', $service->normalize(''));
    }

    public function test_theme_generator_receives_full_post_and_excludes_business_metadata(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('party planning and preparing for a visit')),
        ]);
        $postText = 'At Rooftop Bars NYC, we help you plan your parties by providing great rooftop bar venues across New York City. We value guest feedback about service and timing.';

        $result = app(GreplioPostThemeGenerator::class)
            ->generate($postText, ['Rooftop Bars NYC', 'New York']);

        $this->assertTrue($result['ok']);
        $this->assertSame('party planning and preparing for a visit', $result['theme']);
        $this->assertSame(7, $result['word_count']);
        $this->assertFalse($result['business_name_present']);
        $this->assertFalse($result['city_present']);
        $this->assertFalse($result['object_or_scene_present']);
        $this->assertSame(1, $result['calls']);
        $request = collect(Http::recorded())->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))[0];
        $userMessage = (string) data_get($request->data(), 'input.1.content');
        $this->assertStringContainsString($postText, $userMessage);
        $this->assertStringContainsString('Google Post:', $userMessage);
        $this->assertStringContainsString('Rooftop Bars NYC', $userMessage);
        $this->assertSame('deepseek-v4-flash', $result['model']);
    }

    public function test_business_name_or_city_presence_triggers_one_correction(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('At La Umbreluțe in Iași, customer feedback and a pleasant experience'))
                ->push($this->textResponse('customer feedback and a pleasant experience')),
        ]);
        $postText = 'La La Umbreluțe, în Iași, atmosfera, echipa și serviciul sunt apreciate, iar feedbackul ne ajută să fim mai buni.';

        $result = app(GreplioPostThemeGenerator::class)
            ->generate($postText, ['La Umbreluțe', 'Iași']);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['calls']);
        $this->assertTrue($result['correction_used']);
        $this->assertStringNotContainsString('La Umbreluțe', $result['theme']);
        $this->assertStringNotContainsString('Iași', $result['theme']);
        $this->assertSame('customer feedback and a pleasant experience', $result['theme']);
    }

    public function test_isolated_object_collapse_is_rejected_and_corrected(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('An hourglass with falling sand'))
                ->push($this->textResponse('patience during busy periods and feedback')),
        ]);
        $postText = 'Ne dorim ca fiecare vizită la restaurant să fie plăcută. În perioadele aglomerate, timpul de așteptare poate varia. Îți mulțumim pentru răbdare și pentru feedback.';

        $result = app(GreplioPostThemeGenerator::class)
            ->generate($postText, ['Berăria Veche', 'Iași']);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['calls']);
        $this->assertTrue($result['correction_used']);
        $this->assertStringNotContainsString('hourglass', $result['theme']);
        $this->assertSame('patience during busy periods and feedback', $result['theme']);
    }

    public function test_scene_or_role_wording_is_rejected_and_corrected(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('Our staff serves diners at the bar with feedback'))
                ->push($this->textResponse('customer feedback and a pleasant experience')),
        ]);
        $postText = 'Atmosfera, echipa și serviciul sunt apreciate, iar feedbackul ne ajută să fim mai buni.';

        $result = app(GreplioPostThemeGenerator::class)
            ->generate($postText, ['La Umbreluțe', 'Iași']);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['calls']);
        $this->assertTrue($result['correction_used']);
        $this->assertStringNotContainsString('staff', $result['theme']);
        $this->assertStringNotContainsString('diners', $result['theme']);
        $this->assertSame('customer feedback and a pleasant experience', $result['theme']);
    }

    public function test_pipeline_generates_one_image_from_category_and_theme_only_and_never_attaches(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('party planning and preparing for a visit')),
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('Rooftop Bars NYC', 'At Rooftop Bars NYC, we help you plan your parties by providing great rooftop bar venues across New York City.', 'bar', 'en', $tenant);
        $post->forceFill(['generated_image_path' => 'google-posts/current/attached.png'])->save();

        $summary = app(GreplioStep20MCategoryPostThemeExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $tenant->id);

        $this->assertSame(1, $summary['counts']['theme_calls']);
        $this->assertSame(1, $summary['counts']['generated']);
        $this->assertSame(0, $summary['counts']['failed']);
        $requests = collect(Http::recorded());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());

        $theme = 'party planning and preparing for a visit';
        $categoryContext = 'hospitality / nightlife';
        $imageRequest = $requests->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))[0];
        $payload = $imageRequest->data();
        $expectedPrompt = app(GreplioStep20MCategoryPostThemeExperimentService::class)->compileImagePrompt($categoryContext, $theme);
        $this->assertSame($expectedPrompt, $payload['prompt']);
        $this->assertSame('gpt-image-2', $payload['model']);
        $this->assertSame('high', $payload['quality']);
        $this->assertSame('1024x1024', $payload['size']);
        $this->assertSame(1, $payload['n']);
        $this->assertStringContainsString($categoryContext, $payload['prompt']);
        $this->assertStringContainsString($theme, $payload['prompt']);
        $this->assertStringNotContainsString('Rooftop Bars NYC', $payload['prompt']);
        $this->assertStringNotContainsString('New York', $payload['prompt']);
        $this->assertStringNotContainsString('we help you plan your parties', $payload['prompt']);

        $manifest = json_decode((string) Storage::disk('local')->get('greplio/review/step20m/current/manifest.json'), true);
        $this->assertCount(1, $manifest['records']);
        $record = $manifest['records'][0];
        $this->assertSame('STEP20M_CATEGORY_POST_THEME_V1', $record['prompt_version']);
        $this->assertSame('bar', $record['business_category']);
        $this->assertSame($categoryContext, $record['category_context']);
        $this->assertSame($theme, $record['post_theme']);
        $this->assertSame(1, $record['theme_calls']);
        $this->assertFalse($record['correction_used']);
        $this->assertSame(1, $record['attempts']);
        $this->assertNotNull($record['image_sha256']);

        $post->refresh();
        $this->assertSame('google-posts/current/attached.png', $post->generated_image_path);
    }

    public function test_final_image_prompt_never_references_prior_visual_systems(): void
    {
        $service = app(GreplioStep20MCategoryPostThemeExperimentService::class);
        $template = GreplioStep20MCategoryPostThemeExperimentService::IMAGE_PROMPT_TEMPLATE;
        foreach (['semantic kernel', 'motif', 'palette', 'visual dna', 'abstraction', 'visual hook', 'season'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, mb_strtolower($template));
        }

        $prompt = $service->compileImagePrompt('restaurant hospitality', 'patience during busy periods and feedback');
        $this->assertStringContainsString('restaurant hospitality', $prompt);
        $this->assertStringContainsString('patience during busy periods and feedback', $prompt);
        $this->assertStringNotContainsString('{{CATEGORY_CONTEXT}}', $prompt);
        $this->assertStringNotContainsString('{{POST_THEME}}', $prompt);
    }

    public function test_image_generation_failure_never_retries(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('patience during busy periods and feedback')),
        ]);
        $generator = $this->mock(GooglePostImageGenerator::class);
        $generator->shouldReceive('generateWithPrompt')->once()->andThrow(new RuntimeException('openai_image_500'));

        [, , $post] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru răbdare și feedback la restaurant.', 'restaurant', 'ro');
        $summary = app(GreplioStep20MCategoryPostThemeExperimentService::class)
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
        [, , $postB] = $this->postFor('Dental Clinic Demo Postify', 'Informații despre îngrijirea dentară și vizită.', 'dental_clinic', 'ro', $tenantB);
        Http::fake();

        $summary = app(GreplioStep20MCategoryPostThemeExperimentService::class)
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
