<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioSanitizedVisualMeaningGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioStep20LSanitizedFullMeaningExperimentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Step 20L — Sanitized Full-Meaning Photo Experiment V1.
 */
class GreplioSanitizedFullMeaningExperimentStep20LTest extends FeatureTest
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

    public function test_sanitizer_receives_full_post_and_category(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('Restaurant hospitality during busy periods, emphasizing changing wait times, patience and a pleasant guest experience.')),
        ]);
        $postText = 'Ne dorim ca fiecare vizită la Berăria Veche să fie una plăcută. În perioadele aglomerate, timpul de așteptare poate varia. Îți mulțumim pentru răbdare și pentru feedback.';

        $result = app(GreplioSanitizedVisualMeaningGenerator::class)
            ->generate($postText, 'restaurant', 'ro', ['Berăria Veche', 'Iași']);

        $this->assertTrue($result['ok']);
        $this->assertSame('Restaurant hospitality during busy periods, emphasizing changing wait times, patience and a pleasant guest experience.', $result['meaning']);
        $this->assertTrue($result['category_context_present']);
        $this->assertTrue($result['primary_message_present']);
        $this->assertFalse($result['business_name_present']);
        $this->assertFalse($result['city_present']);
        $this->assertSame(1, $result['calls']);
        $request = collect(Http::recorded())->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))[0];
        $userMessage = (string) data_get($request->data(), 'input.1.content');
        $this->assertStringContainsString($postText, $userMessage);
        $this->assertStringContainsString('Business category:', $userMessage);
        $this->assertStringContainsString('restaurant', $userMessage);
        $this->assertSame('deepseek-v4-flash', $result['model']);
    }

    public function test_business_name_or_city_presence_triggers_one_correction(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('Restaurant hospitality at La Umbreluțe in Iași with guest feedback and pleasant service.'))
                ->push($this->textResponse('Restaurant hospitality with guest feedback, pleasant service and a welcoming atmosphere for every visit.')),
        ]);
        $postText = 'La La Umbreluțe, în Iași, atmosfera și serviciul sunt apreciate, iar feedbackul ne ajută să fim mai buni.';

        $result = app(GreplioSanitizedVisualMeaningGenerator::class)
            ->generate($postText, 'restaurant', 'ro', ['La Umbreluțe', 'Iași']);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['calls']);
        $this->assertTrue($result['correction_used']);
        $this->assertStringNotContainsString('La Umbreluțe', $result['meaning']);
        $this->assertStringNotContainsString('Iași', $result['meaning']);
    }

    public function test_missing_category_context_is_rejected(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('Guest feedback about timing and pleasant visits is valued and appreciated.'))
                ->push($this->textResponse('Restaurant hospitality where guest feedback about timing and pleasant visits is valued.')),
        ]);
        $postText = 'Vizita la Berăria Veche din Iași, cu timpi de așteptare și feedback.';

        $result = app(GreplioSanitizedVisualMeaningGenerator::class)
            ->generate($postText, 'restaurant', 'ro', ['Berăria Veche', 'Iași']);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['calls']);
        $this->assertTrue($result['correction_used']);
        $this->assertStringContainsString('Restaurant', $result['meaning']);
    }

    public function test_short_category_only_and_metaphor_outputs_are_rejected_after_correction(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::sequence()
                ->push($this->textResponse('A clear glass hourglass with falling sand on a wooden surface.'))
                ->push($this->textResponse('Restaurant hospitality during busy periods, emphasizing changing wait times, patience and a pleasant guest experience.')),
        ]);
        $postText = 'Vizita la Berăria Veche din Iași, cu timpi de așteptare și feedback.';

        $result = app(GreplioSanitizedVisualMeaningGenerator::class)
            ->generate($postText, 'restaurant', 'ro', ['Berăria Veche', 'Iași']);

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['calls']);
        $this->assertTrue($result['correction_used']);
        $this->assertStringContainsString('Restaurant', $result['meaning']);
    }

    public function test_pipeline_generates_one_image_from_sanitized_meaning_only_and_never_attaches(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('Restaurant hospitality with appreciation for guest feedback, warm service and a pleasant visit experience.')),
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $post] = $this->postFor('La Umbreluțe', 'La La Umbreluțe, în Iași, atmosfera, echipa și serviciul sunt apreciate, iar feedbackul ne ajută să fim mai buni.', 'restaurant', 'ro', $tenant);
        $post->forceFill(['generated_image_path' => 'google-posts/current/attached.png'])->save();

        $summary = app(GreplioStep20LSanitizedFullMeaningExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $tenant->id);

        $this->assertSame(1, $summary['counts']['meaning_calls']);
        $this->assertSame(1, $summary['counts']['generated']);
        $this->assertSame(0, $summary['counts']['failed']);
        $requests = collect(Http::recorded());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/responses'))->count());
        $this->assertSame(1, $requests->filter(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))->count());

        $meaning = 'Restaurant hospitality with appreciation for guest feedback, warm service and a pleasant visit experience.';
        $imageRequest = $requests->first(fn ($pair) => str_ends_with((string) $pair[0]->url(), '/images/generations'))[0];
        $payload = $imageRequest->data();
        $expectedPrompt = app(GreplioStep20LSanitizedFullMeaningExperimentService::class)->compileImagePrompt($meaning);
        $this->assertSame($expectedPrompt, $payload['prompt']);
        $this->assertSame('gpt-image-2', $payload['model']);
        $this->assertSame('high', $payload['quality']);
        $this->assertSame('1024x1024', $payload['size']);
        $this->assertSame(1, $payload['n']);
        $this->assertStringContainsString($meaning, $payload['prompt']);
        $this->assertStringNotContainsString('La Umbreluțe', $payload['prompt']);
        $this->assertStringNotContainsString('Iași', $payload['prompt']);
        $this->assertStringNotContainsString('feedbackul ne ajută', $payload['prompt']);

        $manifest = json_decode((string) Storage::disk('local')->get('greplio/review/step20l/current/manifest.json'), true);
        $this->assertCount(1, $manifest['records']);
        $record = $manifest['records'][0];
        $this->assertSame('STEP20L_SANITIZED_VISUAL_MEANING_V1', $record['prompt_version']);
        $this->assertSame('restaurant', $record['business_category']);
        $this->assertSame($meaning, $record['sanitized_visual_meaning']);
        $this->assertSame(1, $record['meaning_calls']);
        $this->assertFalse($record['correction_used']);
        $this->assertSame(1, $record['attempts']);
        $this->assertNotNull($record['image_sha256']);

        $post->refresh();
        $this->assertSame('google-posts/current/attached.png', $post->generated_image_path);
    }

    public function test_image_generation_failure_never_retries(): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response($this->textResponse('Restaurant hospitality during busy periods, emphasizing changing wait times, patience and a pleasant guest experience.')),
        ]);
        $generator = $this->mock(GooglePostImageGenerator::class);
        $generator->shouldReceive('generateWithPrompt')->once()->andThrow(new RuntimeException('openai_image_500'));

        [, , $post] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru răbdare și feedback la restaurant.', 'restaurant', 'ro');
        $summary = app(GreplioStep20LSanitizedFullMeaningExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $post->tenant_id);

        $this->assertSame(1, $summary['counts']['meaning_calls']);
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
        [, , $postB] = $this->postFor('Dental Clinic Demo Postify', 'Informații despre îngrijirea dentară și vizită.', 'dental', 'ro', $tenantB);
        Http::fake();

        $summary = app(GreplioStep20LSanitizedFullMeaningExperimentService::class)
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
