<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\VisualSynthesis\GreplioSimpleGooglePostImagePromptCompiler;
use App\Services\Greplio\VisualSynthesis\GreplioStep20ISimplePromptExperimentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Step 20I — Simple Prompt Image Experiment V1.
 */
class GreplioSimplePromptExperimentStep20ITest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_image_quality', 'high');
        config()->set('services.greplio.google_post_image_output_format', 'png');
    }

    public function test_compiler_wraps_exact_post_text_without_interpretation(): void
    {
        $compiler = app(GreplioSimpleGooglePostImagePromptCompiler::class);
        $postText = 'At Rooftop Bars NYC, we help you plan your parties by providing great rooftop bar venues across New York City.';
        $prompt = $compiler->compile($postText);

        $this->assertSame(
            trim(str_replace(GreplioSimpleGooglePostImagePromptCompiler::POST_PLACEHOLDER, $postText, GreplioSimpleGooglePostImagePromptCompiler::TEMPLATE)),
            $prompt,
        );
        $this->assertStringContainsString($postText, $prompt);
        $this->assertStringStartsWith('Create a professional, high-quality realistic photograph for the Google', $prompt);
        $this->assertStringContainsString('The business name and geographic names in the post are context only.', $prompt);
    }

    public function test_prompt_injects_no_kernel_motif_palette_season_mode_dna_or_headline(): void
    {
        $cases = [
            'At Rooftop Bars NYC, we help you plan your parties at rooftop bar venues across New York City.',
            'La La Umbreluțe, în Iași, atmosfera și serviciul sunt apreciate de clienți.',
            'La Dental Clinic Demo Postify din Iași, puteți solicita informații despre îngrijirea dentară.',
        ];
        $banned = [
            'semantic kernel',
            'truth envelope',
            'specificity budget',
            'visual hook',
            'representation mode',
            'motif',
            'materials',
            'palette',
            'season',
            'visual energy',
            'abstraction level',
            'Visual DNA',
            'shot grammar',
            'headline',
            'text safe area',
            'typography',
            'composition:',
        ];

        foreach ($cases as $postText) {
            $prompt = app(GreplioSimpleGooglePostImagePromptCompiler::class)->compile($postText);
            $lower = mb_strtolower($prompt);
            foreach ($banned as $term) {
                $this->assertStringNotContainsString($term, $lower, $term.' must not appear in the Step 20I prompt.');
            }
        }
    }

    public function test_only_typography_instruction_is_no_readable_text(): void
    {
        $base = str_replace(
            GreplioSimpleGooglePostImagePromptCompiler::POST_PLACEHOLDER,
            '',
            GreplioSimpleGooglePostImagePromptCompiler::TEMPLATE,
        );
        $this->assertSame(1, substr_count($base, 'readable text'));
        $this->assertStringNotContainsString('typography', $base);
        $this->assertStringNotContainsString('text-safe', $base);
        $this->assertStringContainsString('Do not include readable text in the image.', $base);
    }

    public function test_service_generates_one_image_per_post_with_exact_prompt(): void
    {
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
        ]);
        $tenant = $this->createTenant();
        [, , $first] = $this->postFor('Rooftop Bars NYC', 'At Rooftop Bars NYC, we help you plan your parties at rooftop bar venues across New York City.', 'restaurant', 'en', $tenant);
        [, , $second] = $this->postFor('Dental Clinic Demo Postify', 'La Dental Clinic Demo Postify din Iași, puteți solicita informații despre îngrijirea dentară.', 'dental', 'ro', $tenant);
        $first->forceFill(['generated_image_path' => 'google-posts/current/attached.png'])->save();

        $summary = app(GreplioStep20ISimplePromptExperimentService::class)
            ->runForPostIds([(int) $first->id, (int) $second->id], false, (int) $first->tenant_id);

        $this->assertSame(2, $summary['counts']['generated']);
        $this->assertSame(0, $summary['counts']['failed']);
        $this->assertSame(0, $summary['counts']['skipped']);
        $this->assertCount(2, $summary['results']);
        $this->assertSame('generated', $summary['results'][0]['status']);
        $this->assertSame(2, collect(Http::recorded())->filter(
            fn ($pair): bool => str_ends_with((string) $pair[0]->url(), '/images/generations'),
        )->count());

        $requests = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data())->values();
        foreach ([$first, $second] as $index => $post) {
            $payload = $requests[$index];
            $this->assertSame('gpt-image-2', $payload['model']);
            $this->assertSame('high', $payload['quality']);
            $this->assertSame('1024x1024', $payload['size']);
            $this->assertSame('png', $payload['output_format']);
            $this->assertSame(1, $payload['n']);
            $this->assertSame(
                app(GreplioSimpleGooglePostImagePromptCompiler::class)->compile((string) $post->suggested_post_text),
                $payload['prompt'],
            );
            $this->assertSame(['model', 'prompt', 'n', 'size', 'quality', 'output_format'], array_keys($payload));
        }

        $manifest = json_decode((string) Storage::disk('local')->get('greplio/review/step20i/current/manifest.json'), true);
        $this->assertCount(2, $manifest['records']);
        $this->assertSame('STEP20I_SIMPLE_V1', $manifest['prompt_version']);
        $this->assertNotNull($manifest['records'][0]['image_sha256']);
        $this->assertSame('post-'.$first->id.'-step20i-simple.png', basename((string) $manifest['records'][0]['current_image_path']));

        // The experiment must never replace the attached post image or write post rows.
        $first->refresh();
        $this->assertSame('google-posts/current/attached.png', $first->generated_image_path);
        $second->refresh();
        $this->assertNull($second->generated_image_path);
    }

    public function test_service_never_retries_after_a_failed_generation(): void
    {
        [, , $post] = $this->postFor('La Umbreluțe', 'Feedbackul despre atmosferă și echipă ne ajută să fim mai buni.', 'restaurant', 'ro');
        $generator = $this->mock(GooglePostImageGenerator::class);
        $generator->shouldReceive('generateWithPrompt')
            ->once()
            ->andThrow(new RuntimeException('openai_image_500'));
        $this->app->instance(GooglePostImageGenerator::class, $generator);

        $summary = app(GreplioStep20ISimplePromptExperimentService::class)
            ->runForPostIds([(int) $post->id], false, (int) $post->tenant_id);

        $this->assertSame(0, $summary['counts']['generated']);
        $this->assertSame(1, $summary['counts']['failed']);
        $this->assertSame('failed', $summary['results'][0]['status']);
        $this->assertStringContainsString('image_provider:', (string) $summary['results'][0]['reason']);
        $this->assertNull($summary['manifest_path']);
        $this->assertFalse(Storage::disk('local')->exists('greplio/review/step20i/current/manifest.json'));
        $post->refresh();
        $this->assertNull($post->generated_image_path);
    }

    public function test_cross_tenant_posts_are_never_generated(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = Tenant::factory()->create();
        [, , $postA] = $this->postFor('Rooftop Bars NYC', 'Plan your party at a rooftop bar venue.', 'restaurant', 'en', $tenantA);
        [, , $postB] = $this->postFor('Berăria Veche', 'Vă mulțumim pentru răbdare și feedback.', 'restaurant', 'ro', $tenantB);
        Http::fake();

        $summary = app(GreplioStep20ISimplePromptExperimentService::class)
            ->runForPostIds([(int) $postA->id, (int) $postB->id], true, (int) $tenantA->id);

        $this->assertSame('planned', $summary['results'][0]['status']);
        $this->assertSame('skipped', $summary['results'][1]['status']);
        $this->assertSame('cross_tenant_skipped', $summary['results'][1]['reason']);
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
