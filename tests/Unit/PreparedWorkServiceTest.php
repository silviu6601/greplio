<?php

namespace Tests\Unit;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\Prospects\PreparedWorkSchemas;
use App\Services\Prospects\PreparedWorkService;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

class PreparedWorkServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.ai_brain.enabled', true);
        $this->ensurePrompt();
    }

    private function ensurePrompt(): void
    {
        $feature = AiBrainFeature::query()->firstOrCreate(
            ['key' => 'profile_optimisation'],
            ['name' => 'Profile optimisation', 'status' => 'foundation'],
        );

        DB::table('ai_brain_prompts')->updateOrInsert(
            ['ai_brain_feature_id' => $feature->getKey(), 'key' => 'prepared_work_generation', 'version' => 1],
            [
                'title' => 'Adaptive prepared work generation',
                'body' => 'Generate prepared work from validated business evidence.',
                'system_template' => 'Use only supplied business facts. Return only the required JSON schema.',
                'user_template' => "Business: {{business_name}}\n\nValidated business facts:\n{{business_facts}}",
                'variables' => json_encode(['business_name', 'business_facts']),
                'model_settings' => json_encode(['route' => 'generation']),
                'output_schema' => json_encode(PreparedWorkSchemas::generation()),
                'status' => 'active',
                'is_active' => true,
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    private function profile(): array
    {
        return [
            'business_name' => 'NeoQRcode',
            'primary_category' => [
                'displayName' => 'Marketing agency',
                'serviceTypes' => [['displayName' => 'QR code marketing']],
            ],
            'service_items' => [],
            'address' => ['locality' => 'Chicago'],
            'available_attributes' => [
                ['displayName' => 'Credit cards'],
                ['displayName' => 'Online appointments'],
            ],
        ];
    }

    private function profileWithConfiguredService(): array
    {
        return [
            'business_name' => 'NeoQRcode',
            'primary_category' => [
                'displayName' => 'Marketing agency',
                'serviceTypes' => [['displayName' => 'QR code marketing'], ['displayName' => 'Email marketing']],
            ],
            'service_items' => [['name' => 'QR code marketing']],
            'address' => ['locality' => 'Chicago'],
            'available_attributes' => [
                ['displayName' => 'Credit cards'],
            ],
        ];
    }

    private function adaptiveResult(): AiProviderResult
    {
        return new AiProviderResult(
            provider: 'deepseek',
            model: 'deepseek-flash',
            protocol: 'responses',
            content: '{}',
            structured: [
                'description' => [
                    'text' => 'NeoQRcode is a marketing agency in Chicago that helps local businesses create QR code marketing campaigns.',
                    'status' => 'ready_for_approval',
                    'evidence' => 'Authorized primary category and service type.',
                ],
                'services' => [
                    ['name' => 'QR code marketing', 'description' => 'QR code campaigns that connect printed materials to a digital destination.', 'status' => 'ready_for_approval'],
                    ['name' => 'Botox injections', 'description' => 'A service that is not supported by this business.', 'status' => 'needs_confirmation'],
                ],
                'categories' => ['primary' => 'Marketing agency', 'secondary' => []],
                'attributes' => [
                    ['name' => 'Credit cards', 'value' => true, 'status' => 'needs_confirmation'],
                    ['name' => 'Free Wi-Fi', 'value' => true, 'status' => 'needs_confirmation'],
                ],
                'google_posts' => [
                    ['title' => 'Welcome to NeoQRcode', 'body' => 'We create QR code marketing that is easy to use and easy to measure.', 'status' => 'ready_for_approval'],
                    ['title' => 'How QR marketing works', 'body' => 'We connect your printed materials to a simple digital destination.', 'status' => 'ready_for_approval'],
                    ['title' => 'Get in touch', 'body' => 'Contact NeoQRcode to talk about QR code marketing.', 'status' => 'ready_for_approval'],
                ],
                'photo_shot_list' => [
                    'A clean photo of the office or storefront entrance.',
                    'A photo of a recent QR code campaign, with no client information in frame.',
                ],
                'review_growth_plan' => [
                    'steps' => [
                        'Ask genuine recent customers for honest reviews through the business review process.',
                        'Never offer incentives or gate reviews.',
                    ],
                    'status' => 'ready_for_approval',
                ],
                'rationale' => 'Grounded in the authorized marketing category and QR code marketing service type.',
            ],
            inputTokens: 50,
            outputTokens: 60,
            durationMs: 1,
            estimatedCost: 0.000001,
        );
    }

    public function test_adaptive_prepared_work_is_grounded_and_drops_unsupported_services_and_attributes(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($this->adaptiveResult()));

        $prepared = app(PreparedWorkService::class)->build($this->profile(), null, []);

        $this->assertSame('adaptive', $prepared['mode']);
        $this->assertSame('NeoQRcode is a marketing agency in Chicago that helps local businesses create QR code marketing campaigns.', $prepared['description']['text']);

        $serviceNames = collect($prepared['services'])->pluck('name')->all();
        $this->assertContains('QR code marketing', $serviceNames);
        $this->assertNotContains('Botox injections', $serviceNames);
        $this->assertSame('needs_confirmation', collect($prepared['services'])->firstWhere('name', 'QR code marketing')['status']);

        $attributeNames = collect($prepared['attributes'])->pluck('name')->all();
        $this->assertContains('Credit cards', $attributeNames);
        $this->assertNotContains('Free Wi-Fi', $attributeNames);
    }

    public function test_configured_service_is_ready_but_catalog_candidate_needs_confirmation(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'description' => [
                        'text' => 'NeoQRcode is a marketing agency in Chicago offering QR code marketing.',
                        'status' => 'ready_for_approval',
                        'evidence' => 'Configured service.',
                    ],
                    'services' => [
                        ['name' => 'QR code marketing', 'description' => 'QR code campaigns that connect print to digital.', 'status' => 'ready_for_approval'],
                        ['name' => 'Email marketing', 'description' => 'Email campaigns for local businesses.', 'status' => 'ready_for_approval'],
                    ],
                    'categories' => ['primary' => 'Marketing agency', 'secondary' => []],
                    'attributes' => [],
                    'google_posts' => [
                        ['title' => 'Welcome to NeoQRcode', 'body' => 'We offer QR code marketing that is easy to measure.', 'status' => 'ready_for_approval'],
                        ['title' => 'Get in touch', 'body' => 'Contact NeoQRcode about QR code marketing.', 'status' => 'ready_for_approval'],
                        ['title' => 'Plan your campaign', 'body' => 'Talk to us about your next campaign.', 'status' => 'ready_for_approval'],
                    ],
                    'photo_shot_list' => ['Office entrance photo.', 'A sample QR campaign with no client information.'],
                    'review_growth_plan' => ['steps' => ['Ask genuine recent customers for reviews.'], 'status' => 'ready_for_approval'],
                    'rationale' => 'Configured service is confirmed; catalog candidate requires confirmation.',
                ],
                inputTokens: 50,
                outputTokens: 60,
                durationMs: 1,
                estimatedCost: 0.000001,
            )));

        $prepared = app(PreparedWorkService::class)->build($this->profileWithConfiguredService(), null, []);

        $this->assertSame('ready_for_approval', collect($prepared['services'])->firstWhere('name', 'QR code marketing')['status']);
        $this->assertSame('needs_confirmation', collect($prepared['services'])->firstWhere('name', 'Email marketing')['status']);
    }

    public function test_adaptive_output_with_banned_claims_falls_back_to_deterministic(): void
    {
        $result = $this->adaptiveResult();
        $structured = $result->structured;
        $structured['description']['text'] = 'The best, guaranteed #1 marketing agency in Chicago.';
        $banned = new AiProviderResult(
            provider: $result->provider,
            model: $result->model,
            protocol: $result->protocol,
            content: $result->content,
            structured: $structured,
            citations: $result->citations,
            searchCallCount: $result->searchCallCount,
            inputTokens: $result->inputTokens,
            outputTokens: $result->outputTokens,
            durationMs: $result->durationMs,
            estimatedCost: $result->estimatedCost,
            requestId: $result->requestId,
        );

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($banned));

        $prepared = app(PreparedWorkService::class)->build($this->profile(), null, []);

        $this->assertSame('deterministic', $prepared['mode']);
        $this->assertSame('invalid_adaptive_output', $prepared['reason']);
    }

    public function test_review_growth_steps_are_neutral_and_do_not_select_by_sentiment(): void
    {
        $result = $this->adaptiveResult();
        $structured = $result->structured;
        $structured['review_growth_plan'] = [
            'steps' => [
                'Ask satisfied patients for positive reviews.',
                'Ask genuine recent customers for honest reviews.',
            ],
            'status' => 'ready_for_approval',
        ];
        $adaptive = new AiProviderResult(
            provider: $result->provider,
            model: $result->model,
            protocol: $result->protocol,
            content: $result->content,
            structured: $structured,
            citations: $result->citations,
            searchCallCount: $result->searchCallCount,
            inputTokens: $result->inputTokens,
            outputTokens: $result->outputTokens,
            durationMs: $result->durationMs,
            estimatedCost: $result->estimatedCost,
            requestId: $result->requestId,
        );

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($adaptive));

        $prepared = app(PreparedWorkService::class)->build($this->profile(), null, []);
        $steps = mb_strtolower(implode(' ', $prepared['review_growth_plan']['steps']));

        $this->assertStringNotContainsString('satisfied', $steps);
        $this->assertStringNotContainsString('positive reviews', $steps);
        $this->assertStringContainsString('genuine recent customers', $steps);
    }

    public function test_deterministic_fallback_does_not_leak_healthcare_language_into_a_marketing_business(): void
    {
        config()->set('services.ai_brain.enabled', false);

        $prepared = app(PreparedWorkService::class)->build($this->profile(), null, []);
        $shotList = implode(' ', $prepared['photo_shot_list']);
        $postBodies = collect($prepared['google_posts'])->pluck('body')->implode(' ');

        $this->assertSame('deterministic', $prepared['mode']);
        $this->assertStringNotContainsString('patient', mb_strtolower($shotList));
        $this->assertStringNotContainsString('gentle care', mb_strtolower($postBodies));
    }

    public function test_secondary_categories_are_validated_against_applicable_google_categories(): void
    {
        $result = $this->adaptiveResult();
        $structured = $result->structured;
        $structured['categories'] = ['primary' => 'Marketing agency', 'secondary' => ['Marketing agency', 'QR code service']];

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: $result->provider,
                model: $result->model,
                protocol: $result->protocol,
                content: $result->content,
                structured: $structured,
                inputTokens: $result->inputTokens,
                outputTokens: $result->outputTokens,
                durationMs: $result->durationMs,
                estimatedCost: $result->estimatedCost,
            )));

        $profile = $this->profile();
        $profile['category_validation'] = [['displayName' => 'Marketing agency']];
        $prepared = app(PreparedWorkService::class)->build($profile, null, []);

        $this->assertSame('adaptive', $prepared['mode']);
        $this->assertSame(['Marketing agency'], $prepared['categories']['secondary']);
    }

    public function test_unsupported_factual_claims_are_dropped_from_prepared_work(): void
    {
        $result = $this->adaptiveResult();
        $structured = $result->structured;
        $structured['google_posts'][0]['body'] = 'We have been serving since 1987 and are the best agency in town.';

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: $result->provider,
                model: $result->model,
                protocol: $result->protocol,
                content: $result->content,
                structured: $structured,
                inputTokens: $result->inputTokens,
                outputTokens: $result->outputTokens,
                durationMs: $result->durationMs,
                estimatedCost: $result->estimatedCost,
            )));

        $prepared = app(PreparedWorkService::class)->build($this->profile(), null, []);

        $this->assertSame('adaptive', $prepared['mode']);
        $this->assertCount(2, $prepared['google_posts']);
        $bodies = collect($prepared['google_posts'])->pluck('body')->implode(' ');
        $this->assertStringNotContainsString('since 1987', $bodies);
    }

    public function test_fallback_withholds_publishable_content_and_requests_confirmation(): void
    {
        config()->set('services.ai_brain.enabled', false);

        $prepared = app(PreparedWorkService::class)->build([
            'business_name' => 'Roto-Rooter Corporation',
            'primary_category' => ['displayName' => 'Manufacturer'],
            'address' => ['locality' => 'Chicago'],
            'service_items' => [],
        ], null, []);

        $this->assertSame('deterministic', $prepared['mode']);
        $this->assertSame([], $prepared['google_posts']);
        $this->assertSame('needs_confirmation', $prepared['description']['status']);
        $this->assertNotEmpty($prepared['confirmation_requests']);
        $this->assertStringNotContainsString('We offer manufacturer', $prepared['description']['text']);
    }

    public function test_description_without_verified_offering_evidence_is_never_ready_for_approval(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($this->adaptiveResult()));

        $prepared = app(PreparedWorkService::class)->build([
            'business_name' => 'NeoQRcode',
            'primary_category' => ['displayName' => 'Internet marketing service'],
            'service_items' => [],
            'address' => ['locality' => 'Iasi'],
        ], null, []);

        $this->assertSame('', $prepared['description']['text']);
        $this->assertSame('needs_confirmation', $prepared['description']['status']);
    }

    private function resultWithDescription(string $text): AiProviderResult
    {
        $base = $this->adaptiveResult();

        return new AiProviderResult(
            provider: $base->provider,
            model: $base->model,
            protocol: $base->protocol,
            content: '{}',
            structured: [...(array) $base->structured, 'description' => ['text' => $text, 'status' => 'ready_for_approval', 'evidence' => 'Grounded.']],
            inputTokens: 50,
            outputTokens: 60,
            durationMs: 1,
            estimatedCost: 0.000001,
        );
    }

    public function test_a_founding_year_is_allowed_only_when_the_evidence_states_it(): void
    {
        $text = 'NeoQRcode is a marketing agency in Chicago that has helped local businesses with QR code marketing since 1973.';
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->twice()->andReturn($this->resultWithDescription($text)));

        $grounded = app(PreparedWorkService::class)->build($this->profile(), ['description' => 'Founded in 1973, we help local businesses since day one.'], []);
        $ungrounded = app(PreparedWorkService::class)->build($this->profile(), ['description' => 'We help local businesses.'], []);

        $this->assertSame('adaptive', $grounded['mode']);
        $this->assertSame($text, $grounded['description']['text']);
        $this->assertSame('deterministic', $ungrounded['mode']);
    }

    public function test_a_truncated_first_response_is_retried_once(): void
    {
        $calls = 0;
        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use (&$calls): void {
            $mock->shouldReceive('run')->twice()->andReturnUsing(function () use (&$calls): AiProviderResult {
                if (++$calls === 1) {
                    throw new AiBrainException('empty_response', 'truncated');
                }

                return $this->adaptiveResult();
            });
        });

        $prepared = app(PreparedWorkService::class)->build($this->profile(), null, []);

        $this->assertSame('adaptive', $prepared['mode']);
        $this->assertSame(2, $calls);
    }

    public function test_public_listing_services_are_sent_to_the_model_as_the_business_services(): void
    {
        config()->set('services.prospect_intelligence.ai_enabled', true);
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')
            ->once()
            ->withArgs(fn (string $provider, ?string $model, array $payload): bool => str_contains((string) $payload['prompt'], 'Sewer Repair')
                && str_contains((string) $payload['prompt'], 'Romanian'))
            ->andReturn($this->adaptiveResult()));

        app(PreparedWorkService::class)->buildPublic([
            'business_name' => 'Exemplu Instalatii',
            'category' => 'Plumber',
            'address' => 'Strada Exemplu 1, Iasi',
            'services' => [['title' => 'Sewer Repair', 'snippet' => 'Repairs sewer lines.', 'category' => 'Service']],
        ], [], ['country' => 'Romania', 'language' => 'ro', 'keywords' => []]);
    }

    public function test_an_owner_description_about_the_business_is_offering_evidence_but_placeholder_text_is_not(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->twice()->andReturn($this->adaptiveResult()));
        $profile = ['business_name' => 'Village West Veterinary', 'primary_category' => ['displayName' => 'Animal hospital'], 'service_items' => [], 'address' => ['locality' => 'Chicago']];

        $own = app(PreparedWorkService::class)->build($profile, ['description' => 'Village West Veterinary provides primary and urgent care for dogs and cats in Ukrainian Village.'], []);
        $placeholder = app(PreparedWorkService::class)->build($profile, ['description' => 'ACMESoftwareGroup is a leading technology firm specializing in innovative software solutions for businesses.'], []);

        $this->assertNotSame('', $own['description']['text']);
        $this->assertSame('', $placeholder['description']['text']);
        $this->assertSame('needs_confirmation', $placeholder['description']['status']);
    }

    public function test_since_a_year_is_allowed_when_the_year_is_grounded_even_if_the_word_since_is_not(): void
    {
        $text = 'Example Salon is a hair salon in Chicago. Since 1973 the salon has focused on precision cuts and color.';
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->twice()->andReturn($this->resultWithDescription($text)));

        $grounded = app(PreparedWorkService::class)->build($this->profile(), ['description' => 'Founded in 1973, Example Salon is a Chicago leader in hair artistry.'], []);
        $ungrounded = app(PreparedWorkService::class)->build($this->profile(), ['description' => 'Example Salon is a Chicago hair salon.'], []);

        $this->assertSame('adaptive', $grounded['mode']);
        $this->assertSame('deterministic', $ungrounded['mode']);
    }

    public function test_booking_methods_are_never_listed_as_services(): void
    {
        $base = $this->adaptiveResult();
        $structured = (array) $base->structured;
        $structured['services'] = [
            ['name' => 'Appointment booking', 'description' => 'Book a visit by phone.', 'status' => 'ready_for_approval'],
        ];
        $result = new AiProviderResult(
            provider: $base->provider,
            model: $base->model,
            protocol: $base->protocol,
            content: '{}',
            structured: $structured,
            inputTokens: 50,
            outputTokens: 60,
            durationMs: 1,
            estimatedCost: 0.000001,
        );
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock->shouldReceive('run')->once()->andReturn($result));

        $profile = $this->profile();
        $profile['service_items'] = [['name' => 'Appointment booking']];
        $prepared = app(PreparedWorkService::class)->build($profile, null, []);

        $this->assertSame([], $prepared['services']);
    }

    public function test_hyphenated_free_dietary_descriptors_are_not_treated_as_free_offers(): void
    {
        $method = new \ReflectionMethod(PreparedWorkService::class, 'bannedClaims');
        $service = app(PreparedWorkService::class);

        $this->assertFalse($method->invoke($service, 'Chicago-style deep-dish pizza with a gluten-free option.', ''));
        $this->assertTrue($method->invoke($service, 'Get a free estimate today.', ''));
        $this->assertFalse($method->invoke($service, 'Get a free estimate today.', 'Free estimates on every job'));
    }
}
