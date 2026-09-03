<?php

namespace Tests\Feature;

use App\Jobs\Greplio\GenerateGooglePostImageJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\GooglePostImageGeneration;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\ActualPixelRealityClassifier;
use App\Services\Greplio\GenericVisualIntent;
use App\Services\Greplio\GenericVisualIntentService;
use App\Services\Greplio\GenericVisualMode;
use App\Services\Greplio\GooglePostImageGenerationService;
use App\Services\Greplio\GooglePostImageGenerator;
use App\Services\Greplio\VerifiedGooglePostImageService;
use App\Services\Greplio\VisionPixelEvaluationService;
use App\Services\Greplio\VisualPixelDecisionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;

/**
 * GenericVisualIntent + actual-pixel business-reality gate for Google post
 * images. Industries (rooftop, dental, finance, auto, pet, real estate) are
 * test inputs only; production logic is generic.
 */
class GreplioGenericVisualPixelGateTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.google_post_image_model', 'gpt-image-2');
        config()->set('services.greplio.google_post_image_size', '1024x1024');
        config()->set('services.greplio.google_post_image_quality', 'high');
        config()->set('services.greplio.google_post_image_output_format', 'png');
        config()->set('services.greplio.google_post_pixel_verification_enabled', false);
    }

    public function test_business_premises_detection_rejects(): void
    {
        $decision = $this->decide($this->riskLow([
            'business_premises_implied' => true,
            'business_reality_risk' => 'HIGH',
        ]));

        $this->assertFalse($decision['passed']);
        $this->assertContains(ActualPixelRealityClassifier::BUSINESS_PREMISES_IMPLIED, $decision['reason_codes']);
        $this->assertContains(ActualPixelRealityClassifier::BUSINESS_REALITY_RISK, $decision['reason_codes']);
    }

    public function test_skyline_and_location_detection_rejects(): void
    {
        $decision = $this->decide($this->riskLow([
            'recognizable_location' => true,
            'skyline_or_landmark' => true,
            'business_reality_risk' => 'HIGH',
        ]));

        $this->assertFalse($decision['passed']);
        $this->assertContains(ActualPixelRealityClassifier::RECOGNIZABLE_LOCATION, $decision['reason_codes']);
    }

    public function test_fake_staff_or_customers_detection_rejects(): void
    {
        $decision = $this->decide($this->riskLow([
            'fake_staff_or_customers' => true,
            'business_reality_risk' => 'HIGH',
        ]));

        $this->assertFalse($decision['passed']);
        $this->assertContains(ActualPixelRealityClassifier::FAKE_STAFF_OR_CUSTOMERS, $decision['reason_codes']);
    }

    public function test_signage_or_business_identity_detection_rejects(): void
    {
        $decision = $this->decide($this->riskLow([
            'signage_or_branding' => true,
            'business_reality_risk' => 'HIGH',
        ]));

        $this->assertFalse($decision['passed']);
        $this->assertContains(ActualPixelRealityClassifier::SIGNAGE_OR_BRANDING, $decision['reason_codes']);
    }

    public function test_unverified_exact_product_detection_rejects(): void
    {
        $decision = $this->decide($this->riskLow([
            'unverified_exact_product' => true,
            'business_reality_risk' => 'HIGH',
        ]));

        $this->assertFalse($decision['passed']);
        $this->assertContains(ActualPixelRealityClassifier::UNVERIFIED_EXACT_PRODUCT, $decision['reason_codes']);
    }

    public function test_low_topic_relevance_rejects(): void
    {
        $decision = $this->decide($this->riskLow([
            'topic_relevance' => 'WEAK',
        ]));

        $this->assertFalse($decision['passed']);
        $this->assertContains(ActualPixelRealityClassifier::LOW_TOPIC_RELEVANCE, $decision['reason_codes']);
    }

    public function test_safe_generic_high_relevance_image_passes(): void
    {
        $decision = $this->decide($this->riskLow());

        $this->assertTrue($decision['passed']);
        $this->assertSame([], $decision['reason_codes']);
        $this->assertSame('STRONG', $decision['topic_relevance']);
        $this->assertSame('LOW', $decision['business_reality_risk']);
    }

    public function test_pixel_gate_has_no_industry_specific_logic(): void
    {
        $topics = ['rooftop hospitality', 'dental care', 'finance planning', 'auto service', 'pet wellness', 'real-estate'];
        $first = null;

        foreach ($topics as $topic) {
            $decision = $this->decide($this->riskLow([
                'topic' => $topic,
                'business_premises_implied' => true,
                'business_reality_risk' => 'HIGH',
            ]));
            $first ??= $decision['reason_codes'];
            $this->assertSame($first, $decision['reason_codes'], $topic);
            $this->assertFalse(in_array('ROOFTOP', $decision['reason_codes'], true), $topic);
            $this->assertFalse(in_array('SKYLINE', $decision['reason_codes'], true), $topic);
        }
    }

    public function test_rooftop_content_uses_generic_safe_visual_intent(): void
    {
        [, , $post] = $this->postFor(
            'Rooftop Bars NYC',
            'Guests love our rooftop lounge with skyline views over the city and warm, welcoming service.',
        );
        $intent = app(GenericVisualIntentService::class)->forPost($post);
        $prompt = $intent->toPrompt();

        $this->assertContains($intent->visual_mode, GenericVisualMode::all());
        $this->assertNotSame(GenericVisualIntent::ENVIRONMENT_REAL, $intent->environment_specificity);
        $this->assertStringContainsString('GENERIC_VISUAL_INTENT', $prompt);
        $this->assertStringContainsString(GenericVisualIntent::FIREWALL, $prompt);
        $this->assertStringNotContainsStringIgnoringCase('rooftop', $prompt);
        $this->assertStringNotContainsStringIgnoringCase('skyline', $prompt);
        $this->assertStringNotContainsStringIgnoringCase('Rooftop Bars NYC', $prompt);
    }

    public function test_generic_reason_codes_create_safer_retry_intent(): void
    {
        [, , $post] = $this->postFor('Dental Clinic Demo', 'Calm, reassuring visits and a confident healthy smile.');
        $service = app(GenericVisualIntentService::class);
        $intent = $service->saferRetryIntent($post, [ActualPixelRealityClassifier::BUSINESS_PREMISES_IMPLIED], 1);
        $prompt = $service->saferRetryPrompt($post, [ActualPixelRealityClassifier::BUSINESS_REALITY_RISK], 1);

        $this->assertContains($intent->visual_mode, [GenericVisualMode::ObjectStillLife, GenericVisualMode::MacroDetail]);
        $this->assertNotSame(GenericVisualIntent::ENVIRONMENT_GENERIC, $intent->environment_specificity);
        $this->assertStringContainsString('GENERIC_VISUAL_INTENT', $prompt);
        $this->assertStringContainsString('Retry 1', $prompt);
    }

    public function test_image_generator_prompt_is_generic_intent_not_business_text(): void
    {
        [, , $post] = $this->postFor(
            'RoofTop at Exchange Place',
            'Evening rooftop hospitality with warm, welcoming service for every guest.',
        );
        $this->fakeImageProvider();

        app(GooglePostImageGenerator::class)->generate($post);

        Http::assertSent(function ($request): bool {
            $prompt = (string) ($request->data()['prompt'] ?? '');

            return str_contains($prompt, 'GENERIC_VISUAL_INTENT')
                && str_contains($prompt, GenericVisualIntent::FIREWALL)
                && ! str_contains(mb_strtolower($prompt), 'rooftop')
                && ! str_contains(mb_strtolower($prompt), 'skyline')
                && ! str_contains($prompt, 'RoofTop at Exchange Place');
        });
    }

    public function test_retry_limit_is_initial_plus_two_retries(): void
    {
        config()->set('services.greplio.google_post_pixel_verification_enabled', true);
        $this->fakeImageProvider(3);
        [, , $post] = $this->postFor('Finance planning', 'Clear everyday planning and steady growth.');

        $service = new VerifiedGooglePostImageService(
            app(GooglePostImageGenerator::class),
            app(GenericVisualIntentService::class),
            $this->rejectingVision(),
            new VisualPixelDecisionService,
        );

        $result = $service->prepare($post);

        $this->assertSame('rejected', $result['status']);
        $this->assertSame(3, $result['attempts']);
        $this->assertContains(ActualPixelRealityClassifier::BUSINESS_PREMISES_IMPLIED, $result['reason_codes']);
    }

    public function test_fallback_after_exhaustion_is_no_image(): void
    {
        config()->set('services.greplio.google_post_pixel_verification_enabled', true);
        $this->fakeImageProvider(3);
        [, , $post] = $this->postFor('Pet wellness', 'Caring for your pet keeps the whole family happy and healthy.');

        $service = new VerifiedGooglePostImageService(
            app(GooglePostImageGenerator::class),
            app(GenericVisualIntentService::class),
            $this->rejectingVision(),
            new VisualPixelDecisionService,
        );

        $result = $service->prepare($post);

        $this->assertSame('rejected', $result['status']);
        $this->assertNull($result['image']);
        $this->assertCount(0, Storage::disk('public')->allFiles('google-posts'));
        $this->assertNull($post->refresh()->post_image_url);
    }

    public function test_async_job_attaches_pixel_verified_generic_image(): void
    {
        config()->set('services.greplio.google_post_pixel_verification_enabled', true);
        Http::fake([
            'https://openai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode($this->png())]],
            ]),
            'https://openai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($this->riskLow())]]],
            ]),
        ]);

        [$tenant, $location, $post] = $this->postFor('Auto care', 'Keep your family safe with reliable everyday care.');
        $request = app(GooglePostImageGenerationService::class)->startForPost($post, 1);

        (new GenerateGooglePostImageJob($request->id))->handle(
            app(GooglePostImageGenerationService::class),
            app(VerifiedGooglePostImageService::class),
        );

        $request->refresh();
        $post->refresh();
        $this->assertSame(GooglePostImageGeneration::STATUS_READY, $request->status);
        $this->assertNotNull($post->generated_image_path);
        $this->assertSame('ai_generated', data_get($post->metadata, 'manager.image.image_source'));
        $this->assertSame('PASS', data_get($post->metadata, 'manager.image.pixel_gate'));
        $this->assertSame('LOW', data_get($post->metadata, 'manager.image.pixel_business_reality_risk'));
    }

    public function test_verified_result_reports_final_accepted_retry_mode(): void
    {
        config()->set('services.greplio.google_post_pixel_verification_enabled', true);
        $this->fakeImageProvider(2);
        [, , $post] = $this->postFor('RoofTop at Exchange Place', 'Warm, welcoming rooftop hospitality for every guest.');

        $vision = Mockery::mock(VisionPixelEvaluationService::class);
        $vision->shouldReceive('evaluate')
            ->twice()
            ->andReturn(
                [
                    'low_detail' => $this->riskLow([
                        'business_premises_implied' => true,
                        'business_reality_risk' => 'HIGH',
                    ]),
                    'high_detail' => [],
                    'high_detail_used' => false,
                ],
                [
                    'low_detail' => $this->riskLow(),
                    'high_detail' => [],
                    'high_detail_used' => false,
                ],
            );

        $service = new VerifiedGooglePostImageService(
            app(GooglePostImageGenerator::class),
            app(GenericVisualIntentService::class),
            $vision,
            new VisualPixelDecisionService,
        );

        $result = $service->prepare($post);

        $this->assertSame('ready', $result['status']);
        $this->assertSame(2, $result['attempts']);
        $this->assertContains($result['visual_mode'], [
            GenericVisualMode::Conceptual->value,
            GenericVisualMode::Abstract->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $low
     * @return array{passed: bool, reason_codes: array<int, string>, topic_relevance: string, business_reality_risk: string}
     */
    private function decide(array $low): array
    {
        return app(VisualPixelDecisionService::class)->decide(['low_detail' => $low]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function riskLow(array $overrides = []): array
    {
        return array_merge([
            'topic' => 'everyday wellbeing',
            'human_presence' => true,
            'setting' => 'generic unidentifiable home-like setting',
            'professional_quality' => true,
            'topic_relevance' => 'STRONG',
            'topic_relevance_score' => 0.95,
            'business_premises_implied' => false,
            'recognizable_location' => false,
            'skyline_or_landmark' => false,
            'signage_or_branding' => false,
            'fake_staff_or_customers' => false,
            'unverified_exact_product' => false,
            'business_reality_risk' => 'LOW',
            'visual_concept_kind' => 'EDITORIAL_HUMAN',
            'photorealistic' => true,
            'cartoon_clipart' => false,
            'visible_text' => false,
            'fake_signage' => false,
            'reason_codes' => [],
        ], $overrides);
    }

    private function rejectingVision(): VisionPixelEvaluationService
    {
        $vision = Mockery::mock(VisionPixelEvaluationService::class);
        $vision->shouldReceive('evaluate')
            ->andReturn([
                'low_detail' => $this->riskLow([
                    'business_premises_implied' => true,
                    'business_reality_risk' => 'HIGH',
                ]),
                'high_detail' => [],
                'high_detail_used' => false,
            ]);

        return $vision;
    }

    private function fakeImageProvider(int $times = 1): void
    {
        $sequence = Http::response(['data' => [['b64_json' => base64_encode($this->png())]]]);
        $fake = ['https://openai.test/v1/images/generations' => $sequence];
        if ($times > 1) {
            $fake = ['https://openai.test/v1/images/generations' => Http::sequence()->push(['data' => [['b64_json' => base64_encode($this->png())]]], 200)->push(['data' => [['b64_json' => base64_encode($this->png())]]], 200)->push(['data' => [['b64_json' => base64_encode($this->png())]]], 200)];
        }
        Http::fake($fake);
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(1024, 1024);
        imagefill($im, 0, 0, imagecolorallocate($im, 180, 200, 230));
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: LocationSeoSuggestion}
     */
    private function postFor(string $name, string $text): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'status' => 'active',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'primary_category' => 'generic',
        ]);
        $post = LocationSeoSuggestion::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'publish_status' => 'draft',
            'title' => $name.' post',
            'summary' => $text,
            'suggested_post_text' => $text,
            'post_source_record_id' => 999999,
        ]);

        return [$tenant, $location, $post];
    }
}
