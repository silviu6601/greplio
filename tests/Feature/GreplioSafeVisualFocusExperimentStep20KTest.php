<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioSafeVisualFocusGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioSafeVisualPhotoBriefGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioStep20KSafeVisualFocusExperimentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Step 20K — Safe Visual Focus Image Experiment V1.
 */
class GreplioSafeVisualFocusExperimentStep20KTest extends FeatureTest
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

    public function test_focus_generator_sends_full_post_and_returns_short_focus(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('leaving feedback')),
        ]);
        $postText = 'La La Umbreluțe, în Iași, atmosfera, echipa și serviciul sunt apreciate, iar feedbackul ne ajută să fim mai buni.';

        $result = app(GreplioSafeVisualFocusGenerator::class)->generate($postText, 'La Umbreluțe', 'Iași');

        $this->assertTrue($result['ok']);
        $this->assertSame('leaving feedback', $result['focus']);
        $this->assertSame(2, $result['word_count']);
        $request = collect(Http::recorded())->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))[0];
        $messages = $request->data()['input'];
        $this->assertStringContainsString($postText, $messages[1]['content']);
    }

    public function test_vague_focus_is_rejected(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('Great service')),
        ]);

        $result = app(GreplioSafeVisualFocusGenerator::class)->generate('The restaurant offers great service.', 'Berăria Veche', 'Iași');

        $this->assertFalse($result['ok']);
        $this->assertSame('vague_focus', $result['reason']);
        $this->assertNull($result['focus']);
    }

    public function test_focus_with_business_name_or_city_is_rejected(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('Berăria Veche terrace')), // name leaks in
        ]);

        $result = app(GreplioSafeVisualFocusGenerator::class)->generate('Vizita la Berăria Veche din Iași.', 'Berăria Veche', 'Iași');
        $this->assertFalse($result['ok']);
        $this->assertSame('focus_business_metadata', $result['reason']);

        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('Iași waiting')),
        ]);
        $cityResult = app(GreplioSafeVisualFocusGenerator::class)->generate('Vizita la Berăria Veche din Iași.', 'Berăria Veche', 'Iași');
        $this->assertFalse($cityResult['ok']);
        $this->assertSame('focus_business_metadata', $cityResult['reason']);
    }

    public function test_overlong_focus_is_rejected(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('a detailed scene with too many words to be a short focus')),
        ]);

        $result = app(GreplioSafeVisualFocusGenerator::class)->generate('Post text about a visit.');

        $this->assertFalse($result['ok']);
        $this->assertSame('focus_word_count', $result['reason']);
    }

    public function test_photo_brief_receives_focus_only(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('A hand holding a phone while leaving a short public note.')),
        ]);

        $result = app(GreplioSafeVisualPhotoBriefGenerator::class)->generate('leaving feedback', 'La Umbreluțe', 'Iași');

        $this->assertTrue($result['ok']);
        $this->assertSame('A hand holding a phone while leaving a short public note.', $result['brief']);
        $request = collect(Http::recorded())->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))[0];
        $userMessage = (string) data_get($request->data(), 'input.1.content');
        $this->assertStringContainsString('leaving feedback', $userMessage);
        $this->assertStringNotContainsString('La Umbreluțe', $userMessage);
        $this->assertStringNotContainsString('Iași', $userMessage);
        $this->assertStringNotContainsString('Google Post', $userMessage);
    }

    public function test_pipeline_generates_one_image_with_brief_only_prompt_and_never_attaches(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('leaving feedback'))
                ->push($this->textResponse('A hand holding a phone while leaving a short public note.')),
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('La Umbreluțe', 'La La Umbreluțe, în Iași, atmosfera și serviciul sunt apreciate, iar feedbackul ne ajută să fim mai buni.', 'restaurant', 'ro', $tenant);
        $post->forceFill(['generated_image_path' => 'google-posts/current/attached.png'])->save();

        $summary = app(GreplioStep20KSafeVisualFocusExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $tenant->id);

        $this->assertSame(1, $summary['counts']['focus_calls']);
        $this->assertSame(1, $summary['counts']['brief_calls']);
        $this->assertSame(1, $summary['counts']['generated']);
        $this->assertSame(0, $summary['counts']['failed']);
        $requests = collect(Http::recorded());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());
        $this->assertSame(2, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());

        $imageRequest = $requests->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))[0];
        $payload = $imageRequest->data();
        $expectedPrompt = app(GreplioStep20KSafeVisualFocusExperimentService::class)
            ->compileImagePrompt('A hand holding a phone while leaving a short public note.');
        $this->assertSame($expectedPrompt, $payload['prompt']);
        $this->assertSame('gpt-image-2', $payload['model']);
        $this->assertSame('high', $payload['quality']);
        $this->assertSame('1024x1024', $payload['size']);
        $this->assertSame('png', $payload['output_format']);
        $this->assertSame(1, $payload['n']);
        $this->assertStringNotContainsString('La Umbreluțe', $payload['prompt']);
        $this->assertStringNotContainsString('Iași', $payload['prompt']);
        $this->assertStringNotContainsString('feedbackul ne ajută', $payload['prompt']);

        $manifest = json_decode((string) Storage::disk('local')->get('greplio/review/step20k/current/manifest.json'), true);
        $this->assertCount(1, $manifest['records']);
        $record = $manifest['records'][0];
        $this->assertSame('STEP20K_SAFE_VISUAL_FOCUS_V1', $record['prompt_version']);
        $this->assertSame('leaving feedback', $record['safe_visual_focus']);
        $this->assertSame((string) $post->suggested_post_text, $record['focus_source_text']);
        $this->assertSame('A hand holding a phone while leaving a short public note.', $record['photo_brief']);
        $this->assertSame(1, $record['attempts']);
        $this->assertNotNull($record['image_sha256']);

        $post->refresh();
        $this->assertSame('google-posts/current/attached.png', $post->generated_image_path);
    }

    public function test_image_generation_failure_never_retries(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('waiting patiently'))
                ->push($this->textResponse('A person waits calmly by a window in soft daylight.')),
        ]);
        $generator = $this->mock(GooglePostImageGenerator::class);
        $generator->shouldReceive('generateWithPrompt')->once()->andThrow(new RuntimeException('openai_image_500'));

        [, , $post] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru răbdare și feedback.', 'restaurant', 'ro');
        $summary = app(GreplioStep20KSafeVisualFocusExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $post->tenant_id);

        $this->assertSame(1, $summary['counts']['focus_calls']);
        $this->assertSame(1, $summary['counts']['brief_calls']);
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
        [, , $postB] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru răbdare și feedback.', 'restaurant', 'ro', $tenantB);
        Http::fake();

        $summary = app(GreplioStep20KSafeVisualFocusExperimentService::class)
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
