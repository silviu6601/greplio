<?php

namespace Tests\Feature;

use App\Models\ProfileSnapshot;
use App\Services\ProfileAudit\AttributeOpportunityService;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use App\Services\ProfileAudit\ServiceDiscoveryService;
use App\Services\ProfileOptimization\DescriptionPreparationService;
use Mockery;

class IntelligenceQualityTest extends FeatureTest
{
    public function test_description_quality_is_a_classification_not_a_score(): void
    {
        $service = app(DescriptionPreparationService::class);

        $this->assertSame('strong', $service->assessQuality(
            'A neighborhood coffee shop serving single-origin espresso, fresh pastries and light breakfast every day in Chicago.',
            ['business_name' => 'Harbor & Bean', 'services' => ['Espresso', 'Pastries'], 'category' => 'Coffee shop'],
        )['status']);

        $this->assertSame('weak', $service->assessQuality(
            'A cafe.',
            ['business_name' => 'Harbor & Bean', 'services' => ['Espresso'], 'category' => 'Coffee shop'],
        )['status']);

        $this->assertTrue(collect($service->assessQuality('The #1 best coffee shop in the world, guaranteed.')['issues'])
            ->contains(fn (string $issue): bool => str_contains($issue, 'unsupported ranking, guarantee or superlative claim')));
    }

    public function test_prepared_descriptions_are_validated_before_use(): void
    {
        $service = app(DescriptionPreparationService::class);

        $this->assertSame([], $service->validatePrepared('A neighborhood coffee shop serving espresso, pastries and breakfast.'));
        $this->assertNotEmpty($service->validatePrepared('The guaranteed #1 coffee shop in the world.'));
        $this->assertNotEmpty($service->validatePrepared('Visit https://example.com for the best coffee.'));
    }

    public function test_description_opportunity_requires_weak_current_and_valid_prepared_text(): void
    {
        $snapshot = ProfileSnapshot::factory()->create([
            'normalized' => [
                'business_name' => 'Harbor & Bean',
                'description' => 'A cafe.',
                'primary_category' => ['displayName' => 'Coffee shop'],
                'service_items' => [['name' => 'Espresso'], ['name' => 'Pastries']],
            ],
            'capability_matrix' => ['description' => 'available'],
        ]);
        $facts = [[
            'key' => 'business_description',
            'value' => ['text' => 'A neighborhood coffee shop serving single-origin espresso, fresh pastries and light breakfast.'],
            'source_type' => 'customer_confirmed',
            'source_reference' => 'test:description',
            'verification_status' => 'customer_confirmed',
            'observed_at' => now()->toIso8601String(),
            'fresh_until' => now()->addYear()->toIso8601String(),
        ]];

        $weak = app(ComprehensiveProfileAuditService::class)->connected($snapshot, $facts, null);
        $this->assertNotEmpty(collect($weak['opportunities'])->where('field', 'description')->all());

        $snapshot->forceFill([
            'normalized' => [
                'business_name' => 'Harbor & Bean',
                'description' => 'A neighborhood coffee shop serving single-origin espresso, fresh pastries and light breakfast.',
                'primary_category' => ['displayName' => 'Coffee shop'],
                'service_items' => [['name' => 'Espresso'], ['name' => 'Pastries']],
            ],
        ])->save();
        $strong = app(ComprehensiveProfileAuditService::class)->connected($snapshot->refresh(), $facts, null);
        $this->assertSame([], collect($strong['opportunities'])->where('field', 'description')->all());
    }

    public function test_service_discovery_distinguishes_statuses_and_excludes_attributes(): void
    {
        $result = app(ServiceDiscoveryService::class)->discover(
            [
                'service_items' => [
                    ['name' => 'Dental Implants', 'description' => 'Existing description'],
                ],
            ],
            [],
            [
                'pages' => [[
                    'evidence_key' => 'website.services',
                    'headings' => ['Emergency Dentistry', 'Free Wi-Fi', 'Teeth Whitening'],
                    'text' => 'We provide emergency dental appointments and free Wi-Fi in the waiting area.',
                ]],
            ],
            [['keyword' => 'affordable dentures']],
        );
        $services = collect($result['services'])->keyBy('id');

        $this->assertSame('not_evaluated', $services->get($this->serviceSlug('Dental Implants'))['status']);
        $this->assertSame('possible_confirmation', $services->get($this->serviceSlug('Emergency Dentistry'))['status']);
        $this->assertSame('market_opportunity', $services->get($this->serviceSlug('affordable dentures'))['status']);
        $this->assertNull($services->get($this->serviceSlug('Free Wi-Fi')));
    }

    public function test_attribute_opportunities_are_typed_relevant_and_exclude_sensitive_self_identification(): void
    {
        $result = app(AttributeOpportunityService::class)->opportunities(
            [
                ['parent' => 'attributes/has_wheelchair_accessible_entrance', 'displayName' => 'Wheelchair-accessible entrance', 'groupDisplayName' => 'Accessibility', 'valueType' => 'BOOL'],
                ['parent' => 'attributes/pay_credit_card', 'displayName' => 'Accepts credit cards', 'groupDisplayName' => 'Payments', 'valueType' => 'BOOL'],
                ['parent' => 'attributes/women_owned', 'displayName' => 'Women-owned', 'groupDisplayName' => 'Ownership', 'valueType' => 'BOOL'],
                ['parent' => 'attributes/outdoor_seating', 'displayName' => 'Outdoor seating', 'groupDisplayName' => 'Amenities', 'valueType' => 'BOOL'],
            ],
            [],
            ['website_text' => 'wheelchair-accessible entrance and credit cards accepted', 'category' => 'Coffee shop'],
        );

        $questions = collect($result['questions'])->keyBy('attribute_id');

        $this->assertSame('boolean', $questions->get('attributes/has_wheelchair_accessible_entrance')['value_type']);
        $this->assertSame('boolean', $questions->get('attributes/pay_credit_card')['value_type']);
        $this->assertTrue($questions->get('attributes/pay_credit_card')['unknown']);
        $this->assertNull($questions->get('attributes/women_owned'));
        $this->assertContains('attributes/women_owned', $result['sensitive_excluded']);
    }

    public function test_service_discovery_rejects_placeholders_slogans_and_promotional_headings(): void
    {
        $result = app(ServiceDiscoveryService::class)->discover(
            ['service_items' => []],
            [],
            [
                'pages' => [[
                    'evidence_key' => 'website.services',
                    'headings' => [
                        'A future space for something truly spectacular.',
                        'Your trusted local partner',
                        'Coming soon',
                        'Teeth Whitening',
                    ],
                    'text' => 'We provide teeth whitening treatments and are proud to be your trusted local partner.',
                ]],
            ],
        );
        $names = collect($result['services'])->pluck('name')->map(fn (string $name): string => mb_strtolower($name))->all();

        $this->assertContains('teeth whitening', $names);
        $this->assertNotContains('a future space for something truly spectacular', $names);
        $this->assertNotContains('your trusted local partner', $names);
        $this->assertNotContains('coming soon', $names);
    }

    public function test_non_english_service_headings_are_candidates_but_not_forced_confirmations(): void
    {
        $discovery = app(ServiceDiscoveryService::class)->discover(
            ['service_items' => []],
            [],
            [
                'pages' => [[
                    'evidence_key' => 'website.services',
                    'headings' => ['Zahnreinigung', 'Implantate'],
                    'text' => 'Wir bieten professionelle Zahnreinigung und Implantate an.',
                ]],
            ],
        );
        $this->assertContains('Zahnreinigung', collect($discovery['services'])->pluck('name')->all());

        $snapshot = ProfileSnapshot::factory()->create([
            'normalized' => [
                'business_name' => 'Zahnarzt Muster',
                'description' => null,
                'website' => 'https://zahnarzt.example',
                'primary_category' => ['displayName' => 'Zahnarzt'],
                'service_items' => [],
            ],
            'capability_matrix' => ['service_list' => 'available'],
        ]);
        $websites = Mockery::mock(ControlledWebsiteCollector::class);
        $websites->shouldReceive('collect')
            ->once()
            ->with('https://zahnarzt.example')
            ->andReturn([
                'pages' => [[
                    'evidence_key' => 'website.services',
                    'headings' => ['Zahnreinigung', 'Implantate'],
                    'text' => 'Wir bieten professionelle Zahnreinigung und Implantate an.',
                ]],
                'limitations' => [],
            ]);
        $this->app->instance(ControlledWebsiteCollector::class, $websites);

        $audit = app(ComprehensiveProfileAuditService::class)->connected($snapshot, [], null);

        $this->assertEmpty(collect($audit['opportunities'])
            ->filter(fn (array $opportunity): bool => str_contains((string) ($opportunity['title'] ?? ''), 'Service:'))
            ->all());
        $this->assertTrue(collect($audit['service_opportunities'])
            ->contains(fn (array $service): bool => ($service['name'] ?? null) === 'Zahnreinigung'));
    }

    private function serviceSlug(string $name): string
    {
        $tokens = collect(preg_split('/\s+/', mb_strtolower(trim($name))) ?: [])
            ->map(fn (string $token): string => (string) preg_replace('/[^a-z0-9]/', '', $token))
            ->filter(fn (string $token): bool => $token !== '')
            ->sort()
            ->values()
            ->all();

        return implode('-', $tokens);
    }
}
