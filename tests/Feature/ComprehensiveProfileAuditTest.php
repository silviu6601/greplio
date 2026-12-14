<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\ProfileAudits;
use App\Models\AiBrainFeature;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileCapabilityChange;
use App\Models\ProfileSnapshot;
use App\Models\ProspectRightsReview;
use App\Models\User;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\BusinessRequestService;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\LocationAccessService;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use App\Services\ProfileAudit\ProfileCapabilityDriftService;
use App\Services\ProfileAudit\ProfileCapabilityRegistry;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileAnalysisContext;
use App\Services\ProfileOptimization\ProfileAnalysisEngine;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ProfileRetentionService;
use App\Services\Prospects\ProspectBudgetService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

class ComprehensiveProfileAuditTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        ProfileAudit::query()->delete();
        ProfileSnapshot::query()->delete();
        ProfileCapabilityChange::query()->delete();
        $this->seed(AiBrainSeeder::class);
        config()->set('profile_audit.website.allow_in_tests', true);
    }

    public function test_dynamic_registry_keeps_catalogue_state_and_deprecation_separate(): void
    {
        $registry = app(ProfileCapabilityRegistry::class);
        $definitions = $registry->definitionsFor([
            'primary_category' => ['displayName' => 'Coffee shop'],
            'available_attributes' => [
                [
                    'parent' => 'attributes/pay_credit_card',
                    'displayName' => 'Credit cards',
                    'groupDisplayName' => 'Payments',
                    'valueType' => 'BOOL',
                    'valueMetadata' => [['value' => true]],
                    'deprecated' => false,
                ],
                [
                    'parent' => 'attributes/local_specialty',
                    'displayName' => 'Serves local specialty',
                    'groupDisplayName' => 'Highlights',
                    'valueType' => 'BOOL',
                    'deprecated' => true,
                ],
            ],
        ]);

        $credit = collect($definitions)->firstWhere('google_identifier', 'attributes/pay_credit_card');
        $deprecated = collect($definitions)->firstWhere('google_identifier', 'attributes/local_specialty');

        $this->assertSame('implemented', $definitions['website']['implementation_status']);
        $this->assertSame('typed_dynamic_attribute', $credit['implementation_status']);
        $this->assertSame('supported', $credit['status']);
        $this->assertSame('deprecated', $deprecated['status']);
        $this->assertSame('high', $credit['risk']);
        $this->assertArrayHasKey('category_applicability', $credit);
    }

    public function test_public_audit_maps_dataforseo_fields_into_deterministic_findings(): void
    {
        $business = [
            'business_name' => 'RustyBrick, Inc.',
            'category' => 'Software company',
            'address' => '250 W Nyack Rd #200, West Nyack, NY 10994',
            'rating' => 4.7,
            'review_count' => 49,
            'description' => 'Since 1994, RustyBrick has been creating Web and mobile software.',
            'website' => null,
            'phone' => '+1877-467-8789',
            'work_hours' => [
                'monday' => [['open' => ['hour' => 8, 'minute' => 30], 'close' => ['hour' => 18, 'minute' => 0]]],
            ],
            'services' => [[
                'category' => 'Internet Marketing Service',
                'title' => 'Citation Building',
                'snippet' => 'Citations are an important factor.',
                'price' => ['current' => 5, 'currency' => 'CAD', 'is_price_range' => false],
            ]],
            'rating_distribution' => ['1' => 2, '2' => 0, '3' => 2, '4' => 4, '5' => 41],
            'available_attributes' => ['accessibility' => ['has_wheelchair_accessible_entrance']],
            'total_photos' => 35,
            'place_id' => 'ChIJP0warDDowokRfvXMkBqL5Cg',
            'cid' => '2946633002421908862',
        ];

        $result = app(ComprehensiveProfileAuditService::class)->public($business);
        $findings = collect($result['deterministic_findings'])->keyBy('rule_id');

        $this->assertSame('not_triggered', $findings['rating_distribution_reconciles']['result']);
        $this->assertSame('not_triggered', $findings['service_price_currency_inconsistent']['result']);
        $this->assertSame('not_triggered', $findings['services_duplicate_titles']['result']);
        $this->assertSame('not_triggered', $findings['public_photo_count_zero']['result']);
        $this->assertArrayHasKey('service_inventory', $result);
        $this->assertArrayHasKey('profile_field_matrix', $result);
        $this->assertSame('Citation Building', collect($result['service_inventory']['confirmed_offerings'])->firstWhere('name', 'Citation Building')['name'] ?? null);
        $this->assertNotEmpty($result['profile_field_matrix']);
        $this->assertSame('public_observed', collect($result['profile_field_matrix'])->firstWhere('capability_id', 'business_name')['public_read']);
    }

    public function test_coverage_distinguishes_explicit_false_from_unset_and_records_exhaustive_catalogue_count(): void
    {
        [$location] = $this->location();
        $snapshot = $this->snapshot($location, [
            'available_attributes' => [
                [
                    'parent' => 'attributes/pay_credit_card',
                    'displayName' => 'Credit cards',
                    'groupDisplayName' => 'Payments',
                    'valueType' => 'BOOL',
                ],
                [
                    'parent' => 'attributes/serves_vegetarian',
                    'displayName' => 'Vegetarian options',
                    'groupDisplayName' => 'Offerings',
                    'valueType' => 'BOOL',
                ],
            ],
            'current_attributes' => [
                ['name' => 'attributes/pay_credit_card', 'values' => [false]],
            ],
            'media_count' => 4,
            'media_items' => [
                ['locationAssociation' => ['category' => 'EXTERIOR']],
                ['locationAssociation' => ['category' => 'INTERIOR']],
                ['locationAssociation' => ['category' => 'TEAMS']],
                ['locationAssociation' => ['category' => 'PRODUCT']],
            ],
        ]);

        $result = app(ComprehensiveProfileAuditService::class)->connected($snapshot, [], null);
        $rows = collect($result['coverage_ledger']);
        $paid = $rows->firstWhere('google_identifier', 'attributes/pay_credit_card');
        $vegetarian = $rows->firstWhere('google_identifier', 'attributes/serves_vegetarian');

        $this->assertSame('observed', $paid['observed_state']);
        $this->assertSame([false], $paid['observed_value']);
        $this->assertSame('quality_not_evaluated', $paid['evaluation']);
        $this->assertFalse($paid['quality_evaluated']);
        $this->assertSame('not_set', $vegetarian['observed_state']);
        $this->assertSame('quality_not_evaluated', $vegetarian['evaluation']);
        $description = $rows->firstWhere('capability_id', 'description');
        $this->assertSame('observed', $description['observed_state']);
        $this->assertSame('quality_not_evaluated', $description['evaluation']);
        $this->assertFalse($description['quality_evaluated']);
        $this->assertGreaterThan(0, $result['coverage_summary']['quality_not_evaluated_definitions']);
        $this->assertSame(
            collect($result['coverage_ledger'])->where('quality_evaluated', true)->count(),
            $result['coverage_summary']['quality_evaluated_definitions'],
        );
        $prompt = app(ComprehensiveProfileAuditService::class)->promptPayload($result);
        $this->assertContains('quality_not_evaluated', collect($prompt['coverage_ledger'])->pluck('evaluation')->all());
        $this->assertSame([], $result['opportunities']);
        $this->assertTrue($result['coverage_summary']['catalogue_pages_complete']);
        $this->assertSame(
            $result['coverage_summary']['assessed_definitions'],
            count($result['coverage_ledger']),
        );
        $this->assertArrayHasKey('authorized_profile.media_items', $result['evidence_graph']);
    }

    public function test_confirmed_description_different_from_current_produces_prepared_replacement(): void
    {
        [$location] = $this->location();
        $snapshot = $this->snapshot($location, [
            'description' => 'A cafe.',
        ]);
        $facts = [[
            'key' => 'business_description',
            'value' => ['text' => 'A neighborhood coffee shop serving single-origin espresso, fresh pastries and light breakfast every day.'],
            'source_type' => 'customer_confirmed',
            'source_reference' => 'qa:description',
            'verification_status' => 'customer_confirmed',
            'observed_at' => now()->toIso8601String(),
            'fresh_until' => now()->addYear()->toIso8601String(),
        ]];

        $result = app(ComprehensiveProfileAuditService::class)->connected($snapshot, $facts, null);

        $this->assertNotEmpty($result['opportunities']);
        $description = collect($result['opportunities'])->firstWhere('field', 'description');
        $this->assertSame('improvement_identified', $description['status']);
        $this->assertSame('A cafe.', $description['current_value']);
        $this->assertSame(
            'A neighborhood coffee shop serving single-origin espresso, fresh pastries and light breakfast every day.',
            $description['proposed_value'],
        );
        $this->assertSame('confirm_business_description', $description['action_key']);
    }

    public function test_connected_audit_turns_empty_description_media_and_services_into_opportunities(): void
    {
        [$location] = $this->location();
        $snapshot = $this->snapshot($location, [
            'description' => '',
            'media_count' => 0,
            'media_items' => [],
            'service_items' => [],
            'metadata' => ['canModifyServiceList' => true],
        ]);

        $result = app(ComprehensiveProfileAuditService::class)->connected($snapshot, [], null);
        $fields = collect($result['opportunities'])->pluck('field')->all();

        $this->assertContains('description', $fields);
        $this->assertContains('media', $fields);
        $this->assertContains('service_list', $fields);

        $description = collect($result['opportunities'])->firstWhere('field', 'description');
        $this->assertSame('needs_confirmation', $description['status']);
        $this->assertSame('Add a business description', $description['title']);
    }

    public function test_google_read_retrieves_every_attribute_page_and_does_not_call_http_400_unsupported(): void
    {
        [$location] = $this->location();
        $pageTwoCalls = 0;
        $teamId = (string) $location->bundle_team_id;

        $this->mock(BundleSocialClient::class, function (MockInterface $mock) use (&$pageTwoCalls, $teamId): void {
            $mock->shouldReceive('getGoogleBusinessLocation')->once()->andReturn([
                'name' => 'locations/123',
                'languageCode' => 'en',
                'title' => 'Exhaustive Cafe',
                'phoneNumbers' => ['primaryPhone' => '+13125550100'],
                'categories' => ['primaryCategory' => ['name' => 'categories/gcid:coffee_shop', 'displayName' => 'Coffee shop']],
                'storefrontAddress' => ['regionCode' => 'US'],
                'regularHours' => ['periods' => []],
                'openInfo' => ['status' => 'OPEN'],
                'metadata' => ['canHaveFoodMenus' => true],
            ]);
            $mock->shouldReceive('getGoogleBusinessAttributes')->once()->andReturn(['name' => 'attributes', 'attributes' => []]);
            $mock->shouldReceive('getGoogleBusinessAvailableAttributes')
                ->once()
                ->with($teamId, 'en', 'US', 50, null)
                ->andReturn([
                    'attributes' => [['parent' => 'attributes/one', 'displayName' => 'One', 'groupDisplayName' => 'Service options', 'valueType' => 'BOOL']],
                    'attributeMetadata' => [['parent' => 'attributes/one', 'displayName' => 'One', 'groupDisplayName' => 'Service options', 'valueType' => 'BOOL']],
                    'nextPageToken' => 'page-2',
                ]);
            $mock->shouldReceive('getGoogleBusinessAvailableAttributes')
                ->once()
                ->with($teamId, 'en', 'US', 50, 'page-2')
                ->andReturnUsing(function () use (&$pageTwoCalls): array {
                    $pageTwoCalls++;

                    return [
                        'attributes' => [['parent' => 'attributes/two', 'displayName' => 'Two', 'groupDisplayName' => 'Accessibility', 'valueType' => 'BOOL']],
                        'attributeMetadata' => [['parent' => 'attributes/two', 'displayName' => 'Two', 'groupDisplayName' => 'Accessibility', 'valueType' => 'BOOL']],
                        'nextPageToken' => null,
                    ];
                });
            $mock->shouldReceive('getGoogleBusinessServiceList')->once()->andReturn(['name' => 'serviceList']);
            $mock->shouldReceive('getGoogleBusinessMedia')->once()->andReturn(['mediaItems' => [], 'totalMediaItemCount' => 0, 'nextPageToken' => null]);
            $mock->shouldReceive('getGoogleBusinessFoodMenus')->once()->andReturn(['name' => 'foodMenus']);
            $mock->shouldReceive('getGoogleBusinessAvailableCategories')->once()->andReturn(['categories' => []]);
            $mock->shouldReceive('getGoogleBusinessSearchKeywords')->once()->andThrow(new BundleSocialException(403));
            $mock->shouldReceive('getGoogleBusinessPlaceActionLinks')->once()->andThrow(new BundleSocialException(400));
        });

        $snapshot = app(GoogleProfileReadService::class)->refresh($location);

        $this->assertSame(1, $pageTwoCalls);
        $this->assertCount(2, $snapshot->normalized['available_attributes']);
        $this->assertSame('complete', $snapshot->capability_matrix['available_attributes_pagination']);
        $this->assertSame('restricted', $snapshot->capability_matrix['search_keywords']);
        $this->assertSame('documented_unverified', $snapshot->capability_matrix['place_actions']);
        $this->assertArrayHasKey('phoneNumbers', $snapshot->normalized['field_observations']);
        $this->assertDatabaseHas('profile_capability_changes', ['change_type' => 'catalogue_observed']);
    }

    public function test_controlled_website_collector_extracts_same_site_service_evidence_and_blocks_private_urls(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://93.184.216.34/robots.txt' => Http::response("User-agent: *\nAllow: /", 200, ['Content-Type' => 'text/plain']),
            'https://93.184.216.34/' => Http::response(
                '<html><head><title>Example Dental</title></head><body><h1>Example Dental</h1><a href="/services">Services</a><a href="https://other.example/path">Other</a><script>ignore me</script></body></html>',
                200,
                ['Content-Type' => 'text/html'],
            ),
            'https://93.184.216.34/services' => Http::response(
                '<html><head><title>Services</title></head><body><h2>Emergency dentistry</h2><p>We offer emergency dental appointments and preventive care.</p></body></html>',
                200,
                ['Content-Type' => 'text/html'],
            ),
        ]);

        $result = app(ControlledWebsiteCollector::class)->collect('https://93.184.216.34/');

        $this->assertSame('available', $result['status']);
        $this->assertCount(2, $result['pages']);
        $this->assertStringContainsString('Emergency dentistry', $result['pages'][1]['text']);
        $this->assertSame('rejected', app(ControlledWebsiteCollector::class)->validateUrl('http://127.0.0.1/')['state']);
        $this->assertSame('not_fetchable', app(ControlledWebsiteCollector::class)->validateUrl('https://localhost/')['state']);
    }

    public function test_catalogue_drift_creates_research_candidates_and_requires_validate_then_approve(): void
    {
        $drift = app(ProfileCapabilityDriftService::class);
        $changes = $drift->observe(
            current: [[
                'parent' => 'attributes/new_boolean',
                'displayName' => 'New boolean',
                'groupDisplayName' => 'Highlights',
                'valueType' => 'BOOL',
            ]],
            previous: [[
                'parent' => 'attributes/new_boolean',
                'displayName' => 'New boolean',
                'groupDisplayName' => 'Highlights',
                'valueType' => 'ENUM',
            ]],
            category: 'categories/gcid:coffee_shop',
            region: 'US',
            language: 'en',
        );
        $this->assertCount(1, $changes);
        $this->assertSame('type_changed', $changes[0]->change_type);
        $this->assertSame('pending', $changes[0]->status);

        $admin = $this->createAdminUser();
        $drift->validate($changes[0], $admin);
        $drift->approve($changes[0], $admin);

        $this->assertSame('approved', $changes[0]->refresh()->status);
        $this->actingAs($admin);
        $this->assertTrue(ProfileAudits::canAccess());
        $this->get(ProfileAudits::getUrl([], true, 'admin'))->assertSuccessful()->assertSee('Capability registry');
    }

    public function test_semantic_service_discovery_accepts_website_supported_candidate_and_rejects_unrelated_claim(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $prompt = $feature->prompts()->where('key', 'profile_optimization_audit')->where('status', 'active')->firstOrFail();
        $context = $this->semanticContext([
            'website.service.value' => [
                'title' => 'Services',
                'headings' => ['Emergency dentistry'],
                'text' => 'We provide emergency dental appointments and preventive care.',
            ],
        ]);
        $output = [
            'summary' => 'Emergency dentistry appears on the website but not in the visible profile service information.',
            'findings' => [[
                'field' => 'service_list',
                'status' => 'needs_confirmation',
                'current_value' => [],
                'proposed_value' => ['services' => ['Emergency dental appointments']],
                'why_it_matters' => 'Customers searching for urgent dental help should understand that this service is available.',
                'evidence_keys' => ['website.service.value'],
                'action_key' => 'confirm_services',
                'risk_level' => 'medium',
                'requires_customer_input' => true,
                'capability_id' => 'services',
                'opportunity' => 'Confirm emergency dental appointments',
                'confidence' => 'medium',
                'impact_category' => 'customer_decision',
                'uncertainty' => 'The website may not reflect current availability.',
                'verification' => 'Ask the owner to confirm the exact service.',
                'question' => 'Do you currently offer emergency dental appointments?',
            ]],
            'limitations' => ['The owner must confirm current availability.'],
            'no_action' => false,
        ];
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($this->providerResult($output)));

        $analysis = app(ProfileAnalysisEngine::class)->analyze($feature, $prompt, null, $context);

        $this->assertSame('confirm_services', $analysis->output['findings'][0]['action_key']);
        $this->assertSame('website.service.value', $analysis->output['findings'][0]['evidence_keys'][0]);
    }

    public function test_semantic_service_discovery_rejects_a_claim_not_supported_by_website_text(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $prompt = $feature->prompts()->where('key', 'profile_optimization_audit')->where('status', 'active')->firstOrFail();
        $context = $this->semanticContext([
            'website.service.value' => [
                'title' => 'Services',
                'headings' => ['Coffee and pastries'],
                'text' => 'We serve coffee and fresh pastries.',
            ],
        ]);
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn($this->providerResult([
                'summary' => 'A service could be added.',
                'findings' => [[
                    'field' => 'service_list',
                    'status' => 'needs_confirmation',
                    'current_value' => [],
                    'proposed_value' => ['services' => ['Emergency plumbing']],
                    'why_it_matters' => 'Customers could find this service.',
                    'evidence_keys' => ['website.service.value'],
                    'action_key' => 'confirm_services',
                    'risk_level' => 'medium',
                    'requires_customer_input' => true,
                ]],
                'limitations' => [],
                'no_action' => false,
            ])));

        $this->expectException(ProfileOptimizationException::class);
        $this->expectExceptionMessage('not supported');

        app(ProfileAnalysisEngine::class)->analyze($feature, $prompt, null, $context);
    }

    public function test_retention_redacts_comprehensive_coverage_and_evidence_copies(): void
    {
        [$location] = $this->location();
        $audit = ProfileAudit::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'authorized_snapshot_id' => null,
            'status' => 'completed',
            'coverage_summary' => ['numerator' => 2, 'denominator' => 3],
            'coverage_ledger' => [['capability_id' => 'description', 'observed_value' => 'Provider text']],
            'section_analysis' => [['section' => 'Business description']],
            'semantic_opportunities' => [['field' => 'description']],
            'evidence_graph' => ['authorized_profile.description' => ['value' => 'Provider text']],
            'website_evidence' => ['pages' => [['text' => 'Website text']]],
            'retention_expires_at' => now()->subMinute(),
        ]);

        app(ProfileRetentionService::class)->purgeExpired();

        $audit->refresh();
        $this->assertSame('retention_expired', $audit->status);
        $this->assertNull($audit->coverage_summary);
        $this->assertNull($audit->coverage_ledger);
        $this->assertNull($audit->section_analysis);
        $this->assertNull($audit->semantic_opportunities);
        $this->assertNull($audit->evidence_graph);
        $this->assertNull($audit->website_evidence);
    }

    public function test_internal_validation_budget_is_separate_from_public_rights_attestation(): void
    {
        config()->set('services.prospect_intelligence.rights_confirmed', false);
        config()->set('profile_audit.internal_benchmark.enabled', true);
        config()->set('profile_audit.internal_benchmark.authorized_total_usd', 1.00);
        config()->set('profile_audit.internal_benchmark.daily_limit_usd', 1.00);
        $budget = app(ProspectBudgetService::class);
        $reference = 'internal-budget-'.uniqid();
        $rightsBefore = ProspectRightsReview::query()->count();

        $reserved = $budget->reserve(0.05, $reference, internalValidation: true);
        $budget->settle($reference, 0.01);

        $this->assertSame(0.05, $reserved);
        $this->assertDatabaseHas('prospect_budget_reservations', [
            'reference_hash' => hash('sha256', $reference),
            'category' => 'internal_provider',
            'status' => 'settled',
        ]);
        $this->assertSame($rightsBefore, ProspectRightsReview::query()->count());
    }

    public function test_location_resolution_prefers_city_over_dma_region(): void
    {
        config()->set('services.dataforseo.login', 'test-login');
        config()->set('services.dataforseo.password', 'test-password');
        config()->set('services.dataforseo.base_url', 'https://dataforseo.test');
        Cache::forget('dataforseo:google-location:'.hash('sha256', 'tesville'));
        Http::preventStrayRequests();
        Http::fake([
            'https://dataforseo.test/v3/serp/google/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'result' => [
                        ['location_code' => 1, 'location_name' => 'Tesville, TS,United States', 'location_type' => 'DMA Region'],
                        ['location_code' => 2, 'location_name' => 'Tesville,Test State,United States', 'location_type' => 'City'],
                    ],
                ]],
            ]),
        ]);

        $this->assertSame(2, app(DataForSeoClient::class)->resolveLocationCode('Tesville'));
    }

    public function test_keyword_ideas_use_a_country_scoped_labs_location_and_bounded_limit(): void
    {
        config()->set('services.dataforseo.login', 'test-login');
        config()->set('services.dataforseo.password', 'test-password');
        config()->set('services.dataforseo.base_url', 'https://dataforseo.test');
        Cache::forget('dataforseo:labs-location:'.hash('sha256', 'united states'));
        Http::preventStrayRequests();
        Http::fake([
            'https://dataforseo.test/v3/dataforseo_labs/locations_and_languages' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'result' => [
                        ['location_code' => 2840, 'location_name' => 'United States', 'location_type' => 'Country'],
                    ],
                ]],
            ]),
            'https://dataforseo.test/v3/dataforseo_labs/google/keyword_ideas/live' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.012,
                    'result' => [[
                        'location_code' => 2840,
                        'language_code' => 'en',
                        'items' => [[
                            'keyword' => 'emergency dentist',
                            'keyword_info' => ['search_volume' => 1200],
                        ]],
                    ]],
                ]],
            ]),
        ]);

        $result = app(DataForSeoClient::class)->keywordIdeasLive(
            ['dentist', 'dentist', 'emergency dentist'],
            'United States',
            'en',
            500,
        );

        $this->assertSame(0.012, $result['cost_usd']);
        $this->assertSame('emergency dentist', data_get($result, 'items.0.items.0.keyword'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v3/dataforseo_labs/google/keyword_ideas/live')
            && data_get($request->data(), '0.location_code') === 2840
            && data_get($request->data(), '0.keywords') === ['dentist', 'emergency dentist']
            && data_get($request->data(), '0.limit') === 100);
    }

    public function test_google_ads_search_volume_uses_a_city_location_and_flat_items(): void
    {
        config()->set('services.dataforseo.login', 'test-login');
        config()->set('services.dataforseo.password', 'test-password');
        config()->set('services.dataforseo.base_url', 'https://dataforseo.test');
        Cache::forget('dataforseo:ads-location:'.hash('sha256', 'chicago|united states'));
        Http::preventStrayRequests();
        Http::fake([
            'https://dataforseo.test/v3/keywords_data/google_ads/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'result' => [
                        ['location_code' => 1016367, 'location_name' => 'Chicago,Illinois,United States', 'location_type' => 'City'],
                    ],
                ]],
            ]),
            'https://dataforseo.test/v3/keywords_data/google_ads/search_volume/live' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.09,
                    'result' => [
                        ['keyword' => 'dentist near me', 'search_volume' => 27100],
                    ],
                ]],
            ]),
        ]);

        $result = app(DataForSeoClient::class)->keywordSearchVolumeLive(
            ['dentist near me'],
            'Chicago',
            'United States',
            'en',
        );

        $this->assertSame(0.09, $result['cost_usd']);
        $this->assertSame('dentist near me', data_get($result, 'items.0.keyword'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v3/keywords_data/google_ads/search_volume/live')
            && data_get($request->data(), '0.location_code') === 1016367
            && data_get($request->data(), '0.keywords') === ['dentist near me']
            && data_get($request->data(), '0.sort_by') === 'search_volume');
    }

    public function test_repeated_audits_reuse_an_equivalent_pending_owner_question(): void
    {
        [$location, $manager] = $this->location();
        app(LocationAccessService::class)->assign($manager, $location);
        $service = app(BusinessRequestService::class);
        $first = $service->create(
            $location,
            'profile_change_approval',
            'I found one profile change that needs your approval.',
            [
                'action_uuid' => 'action-a',
                'details' => 'First wording from a prior scan.',
                'current_display' => 'Not currently set',
                'proposed_display' => 'A clear factual description.',
                'question' => 'Approve this exact Google Business Profile change?',
                'input_type' => 'profile_change_approval',
                'fields' => ['decision', 'comment'],
            ],
            riskLevel: 'medium',
        );
        $second = $service->create(
            $location,
            'profile_change_approval',
            'I found one profile change that needs your approval.',
            [
                'fields' => ['comment', 'decision'],
                'input_type' => 'profile_change_approval',
                'question' => 'Approve this exact Google Business Profile change?',
                'current_display' => 'Not currently set',
                'proposed_display' => 'A clear factual description.',
                'action_uuid' => 'action-b',
                'details' => 'Slightly different explanation from a later scan.',
            ],
            riskLevel: 'medium',
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $location->businessRequests()->where('status', 'pending')->count());
        $this->assertSame($manager->id, $second->recipients()->value('user_id'));

        $second->forceFill([
            'status' => 'completed',
            'completed_at' => now(),
        ])->save();
        $third = $service->create(
            $location,
            'profile_change_approval',
            'I found one profile change that needs your approval.',
            [
                'action_uuid' => 'action-c',
                'details' => 'A later audit found a reason to ask again.',
                'current_display' => 'Not currently set',
                'proposed_display' => 'A clear factual description.',
                'question' => 'Approve this exact Google Business Profile change?',
                'input_type' => 'profile_change_approval',
                'fields' => ['decision', 'comment'],
            ],
            riskLevel: 'medium',
        );
        $this->assertNotSame($second->id, $third->id);
    }

    /**
     * @return array{0: Location, 1: User}
     */
    private function location(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Exhaustive Cafe',
            'bundle_team_id' => 'team-exhaustive-'.uniqid(),
            'google_account_id' => 'account-exhaustive-'.uniqid(),
            'google_location_id' => 'locations/exhaustive-'.uniqid(),
            'google_location_name' => 'Exhaustive Cafe',
            'google_location_address' => '10 Main St, Chicago, IL 60601',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);

        return [$location, $manager];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function snapshot(Location $location, array $overrides = []): ProfileSnapshot
    {
        return ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'normalized' => array_replace([
                'business_name' => 'Exhaustive Cafe',
                'description' => 'A detailed neighborhood cafe serving coffee, breakfast and lunch every weekday.',
                'website' => 'https://93.184.216.34/',
                'primary_phone' => '+13125550100',
                'address' => ['locality' => 'Chicago', 'regionCode' => 'US'],
                'coordinates' => ['latitude' => 41.88, 'longitude' => -87.63],
                'primary_category' => ['name' => 'categories/gcid:coffee_shop', 'displayName' => 'Coffee shop'],
                'secondary_categories' => [],
                'regular_hours' => ['periods' => []],
                'special_hours' => ['specialHourPeriods' => []],
                'more_hours' => [],
                'service_items' => [],
                'food_menus' => [],
                'media_items' => [],
                'media_count' => 4,
                'current_attributes' => [],
                'available_attributes' => [],
                'metadata' => [],
                'field_observations' => [],
            ], $overrides),
            'capability_matrix' => [
                'location' => 'available',
                'available_attributes' => 'available',
                'available_attributes_pagination' => 'complete',
                'media' => 'available',
                'media_pagination' => 'complete',
            ],
            'expires_at' => now()->addDay(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $evidenceGraph
     */
    private function semanticContext(array $evidenceGraph): ProfileAnalysisContext
    {
        $actions = (new BusinessActionRegistry)->all();

        return new ProfileAnalysisContext(
            mode: ProfileAnalysisContext::PROSPECT,
            businessName: 'Example Dental',
            authorizedProfile: null,
            publicObservation: [
                'business_name' => 'Example Dental',
                'category' => 'Dentist',
                'services' => [],
            ],
            facts: [],
            capabilityMatrix: ['services' => 'unknown'],
            actionRegistry: $actions,
            approvedKnowledge: [],
            operation: 'semantic_service_discovery',
            promptKey: 'profile_optimization_audit',
            projectedInputTokens: 3000,
            maxOutputTokens: 2000,
            operationCostCap: 0.25,
            allowedFields: ['service_list', 'public_profile'],
            sourceEvidenceKeys: array_keys($evidenceGraph),
            comprehensiveAudit: [
                'registry_version' => 'test',
                'coverage_summary' => ['numerator' => 1, 'denominator' => 2],
                'coverage_ledger' => [],
                'evidence_graph' => collect($evidenceGraph)
                    ->map(fn (mixed $value, string $key): array => [
                        'evidence_key' => $key,
                        'value' => $value,
                        'state' => 'observed',
                        'source_class' => 'business_website',
                    ])
                    ->all(),
                'website_evidence' => ['status' => 'available', 'pages' => array_values($evidenceGraph)],
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function providerResult(array $output): AiProviderResult
    {
        return new AiProviderResult(
            provider: 'deepseek',
            model: 'deepseek-flash',
            protocol: 'responses',
            content: '{}',
            structured: $output,
            inputTokens: 500,
            outputTokens: 200,
            durationMs: 10,
            estimatedCost: 0.0001,
        );
    }
}
