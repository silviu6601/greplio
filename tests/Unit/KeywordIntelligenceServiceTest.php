<?php

namespace Tests\Unit;

use App\Models\AiBrainFeature;
use App\Models\AiCostReservation;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\KeywordIntelligenceService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use ReflectionMethod;
use Tests\TestCase;

class KeywordIntelligenceServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.prospect_intelligence.keyword_cache_enabled', false);
        config()->set('services.prospect_intelligence.keyword_local_candidates', false);
        config()->set('services.prospect_intelligence.keyword_related_enabled', false);
    }

    public function test_portfolio_seeds_include_verified_additional_categories_and_category_in_locality(): void
    {
        config()->set('services.ai_brain.enabled', false);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('keywordIdeasLive')
                ->once()
                ->withArgs(function (array $seeds): bool {
                    return $seeds === ['Restaurant Chicago', 'Restaurant', 'Pizza restaurant', 'Italian restaurant'];
                })
                ->andReturn(['items' => [['items' => []]]]);
        });

        app(KeywordIntelligenceService::class)->buildPortfolio(
            [
                'business_name' => 'Little Italy Pizzeria',
                'category' => 'Restaurant',
                'additional_categories' => ['Pizza restaurant', 'Italian restaurant'],
                'services' => [],
            ],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );
    }

    public function test_deterministic_fallback_accepts_only_category_plus_place_searches(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 165000]],
            ['keyword' => 'dentist near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 1830000]],
            ['keyword' => 'delta dental login', 'search_intent_info' => ['main_intent' => 'navigational'], 'keyword_info' => ['search_volume' => 135000]],
            ['keyword' => 'dentist jobs', 'search_intent_info' => ['main_intent' => 'informational'], 'keyword_info' => ['search_volume' => 5000]],
        ];

        $result = $this->runPortfolio($provider, [], [], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ], aiEnabled: false);

        $this->assertSame(['dentist near me'], collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $this->assertSame(['dentist near me'], collect($result['keywords'])->pluck('keyword')->all());
        $this->assertSame('partially_assessed', $result['status']);
        $this->assertNotContains('dental implants', collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $this->assertNotContains('delta dental login', collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $this->assertNotContains('dentist jobs', collect($result['acquisition_keywords'])->pluck('keyword')->all());
    }

    public function test_confirmation_required_acquisition_moves_to_candidate_services_and_not_geo_tracking(): void
    {
        $provider = [
            ['keyword' => 'cosmetic dentistry', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 5000]],
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category'], true),
            $this->record('k2', 'acquisition', 'relevant', ['service:dental-implants']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ]);

        $this->assertSame(['dental implants'], collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $this->assertContains('cosmetic dentistry', collect($result['candidate_services'])->pluck('keyword')->all());
        $this->assertSame(['dental implants'], collect($result['geo_tracking_candidates'])->pluck('keyword')->all());
    }

    public function test_unsupported_supporting_evidence_does_not_ground_an_acquisition_keyword(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['a_fact_that_does_not_exist']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ]);

        $this->assertSame([], $result['acquisition_keywords']);
        $rejected = collect($result['rejected_candidates'])->firstWhere('keyword', 'dental implants');
        $this->assertNotNull($rejected);
        $this->assertSame('insufficient_evidence', $rejected['reason']);
    }

    public function test_discovery_evidence_cannot_override_validated_classification_evidence(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
        ];
        $generated = [
            ['query' => 'emergency dentist', 'intent' => 'commercial', 'supported_by' => ['untrusted discovery text']],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['service:emergency-dentistry']),
            $this->record('k2', 'acquisition', 'relevant', ['service:dental-implants']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Emergency dentistry'], ['name' => 'Dental implants']],
        ], $generated);

        $emergency = collect($result['acquisition_keywords'])->firstWhere('keyword', 'emergency dentist');
        $this->assertNotNull($emergency);
        $this->assertSame(['service:emergency-dentistry'], $emergency['supported_by']);
        $this->assertNotContains('untrusted discovery text', $emergency['supported_by']);
    }

    public function test_duplicate_and_invented_classification_ids_are_rejected(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
            ['keyword' => 'dental cleaning', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 200]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category']),
            $this->record('k1', 'acquisition', 'relevant', ['category']),
            $this->record('k9', 'acquisition', 'relevant', ['category']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ]);

        $this->assertSame([], $result['acquisition_keywords']);
        $rejected = collect($result['rejected_candidates']);
        $this->assertSame('duplicate_classification_id', $rejected->firstWhere('keyword', 'dental cleaning')['reason']);
        $this->assertSame('ai_classification_missing', $rejected->firstWhere('keyword', 'dental implants')['reason']);
    }

    public function test_contradictory_classification_and_relevance_are_rejected(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'irrelevant', ['service:dental-implants']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ]);

        $this->assertSame([], $result['acquisition_keywords']);
        $this->assertSame('classification_relevance_mismatch', collect($result['rejected_candidates'])->first()['reason']);
    }

    public function test_merge_preserves_provider_volume_and_intent_for_ai_generated_candidates(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 5000]],
        ];
        $generated = [
            ['query' => 'dental implants', 'intent' => 'unknown', 'supported_by' => ['service:dental-implants']],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['service:dental-implants']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ], $generated);

        $keyword = $result['acquisition_keywords'][0];
        $this->assertSame('dental implants', $keyword['keyword']);
        $this->assertSame(5000, $keyword['search_volume_national']);
        $this->assertSame('transactional', $keyword['intent']);
    }

    public function test_missing_demand_remains_unavailable_and_national_stays_national_without_locality(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 1000]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['service:dental-implants']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ], locality: '');

        $keyword = $result['acquisition_keywords'][0];
        $this->assertNull($keyword['search_volume_local']);
        $this->assertSame(1000, $keyword['search_volume_national']);
        $this->assertSame('national', $keyword['demand_scope']);
    }

    public function test_zero_local_demand_is_distinct_from_missing_demand(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 1000]],
        ];
        $localVolumes = [
            ['keyword' => 'dental implants', 'search_volume' => 0],
        ];

        $result = $this->runPortfolio($provider, $localVolumes, [
            $this->record('k1', 'acquisition', 'relevant', ['service:dental-implants']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ]);

        $keyword = $result['acquisition_keywords'][0];
        $this->assertSame(0, $keyword['search_volume_local']);
        $this->assertSame('local', $keyword['demand_scope']);
    }

    public function test_geo_tracking_deduplicates_near_identical_variants(): void
    {
        $provider = [
            ['keyword' => 'coffee near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 900]],
            ['keyword' => 'best coffee near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 800]],
            ['keyword' => 'coffee shops', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 700]],
            ['keyword' => 'coffee beans', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 600]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category']),
            $this->record('k2', 'acquisition', 'relevant', ['category']),
            $this->record('k3', 'acquisition', 'relevant', ['category']),
            $this->record('k4', 'product', 'irrelevant'),
        ], [
            'business_name' => 'Blue Bottle Coffee',
            'category' => 'Coffee shop',
            'services' => [],
        ]);

        $this->assertSame(['coffee near me', 'coffee shops'], collect($result['geo_tracking_candidates'])->pluck('keyword')->all());
    }

    public function test_romanian_generic_provider_nouns_do_not_create_distinct_tracking_keywords(): void
    {
        $provider = [
            ['keyword' => 'servicii internet marketing Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 90]],
            ['keyword' => 'agenție internet marketing Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 80]],
            ['keyword' => 'firmă internet marketing Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 70]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category']),
            $this->record('k2', 'acquisition', 'relevant', ['category']),
            $this->record('k3', 'acquisition', 'relevant', ['category']),
        ], [
            'business_name' => 'NeoQRcode',
            'category' => 'Servicii de marketing pe Internet',
            'services' => [],
        ]);

        $this->assertCount(1, $result['geo_tracking_candidates']);
    }

    public function test_customer_need_groups_synonyms_with_no_shared_words_and_keeps_distinct_needs(): void
    {
        $provider = [
            ['keyword' => 'optimizare seo Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 90]],
            ['keyword' => 'pozitionare site pe google Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 80]],
            ['keyword' => 'reclame facebook Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 70]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category'], false, 'optimizare seo'),
            $this->record('k2', 'acquisition', 'relevant', ['category'], false, 'optimizare seo'),
            $this->record('k3', 'acquisition', 'relevant', ['category'], false, 'publicitate social media'),
        ], [
            'business_name' => 'Exemplu Marketing',
            'category' => 'Servicii de marketing pe Internet',
            'services' => [],
        ]);

        $this->assertSame(
            ['optimizare seo Iași', 'reclame facebook Iași'],
            collect($result['geo_tracking_candidates'])->pluck('keyword')->all(),
        );
    }

    public function test_online_digital_and_internet_variants_share_one_tracking_slot_even_with_different_labels(): void
    {
        $provider = [
            ['keyword' => 'marketing online Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 90]],
            ['keyword' => 'marketing digital Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 80]],
            ['keyword' => 'internet marketing Iași', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 70]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category'], false, 'marketing online'),
            $this->record('k2', 'acquisition', 'relevant', ['category'], false, 'marketing digital'),
            $this->record('k3', 'acquisition', 'relevant', ['category'], false, 'internet marketing'),
        ], ['business_name' => 'Exemplu Marketing', 'category' => 'Servicii de marketing pe Internet', 'services' => []]);

        $this->assertCount(1, $result['geo_tracking_candidates']);
    }

    public function test_hvac_synonyms_accepted_but_supplier_training_and_community_rejected(): void
    {
        $provider = [
            ['keyword' => 'plumbing supply', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 90500]],
            ['keyword' => 'plumbing services', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 49500]],
            ['keyword' => 'plumbing apprenticeship', 'search_intent_info' => ['main_intent' => 'informational'], 'keyword_info' => ['search_volume' => 33100]],
            ['keyword' => 'plumbing reddit', 'search_intent_info' => ['main_intent' => 'navigational'], 'keyword_info' => ['search_volume' => 12000]],
            ['keyword' => 'furnace repair', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 27100]],
            ['keyword' => 'air conditioning repair', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 14800]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'product', 'irrelevant'),
            $this->record('k2', 'acquisition', 'relevant', ['service:plumbing']),
            $this->record('k3', 'employment', 'irrelevant'),
            $this->record('k4', 'acquisition', 'relevant', ['service:furnace-repair']),
            $this->record('k5', 'acquisition', 'relevant', ['service:air-conditioning-repair']),
        ], [
            'business_name' => 'Deljo Heating, Cooling & Plumbing',
            'category' => 'Heating contractor',
            'services' => [['name' => 'Furnace repair'], ['name' => 'Air conditioning repair'], ['name' => 'Plumbing']],
        ]);

        $acquisition = collect($result['acquisition_keywords'])->pluck('keyword')->all();
        $this->assertContains('plumbing services', $acquisition);
        $this->assertContains('furnace repair', $acquisition);
        $this->assertContains('air conditioning repair', $acquisition);
        $this->assertNotContains('plumbing supply', $acquisition);
        $this->assertNotContains('plumbing apprenticeship', $acquisition);
        $this->assertNotContains('plumbing reddit', $acquisition);

        $rejected = collect($result['rejected_candidates']);
        $this->assertSame('employment', $rejected->firstWhere('keyword', 'plumbing apprenticeship')['classification']);
        $this->assertSame('navigational', $rejected->firstWhere('keyword', 'plumbing reddit')['classification']);
    }

    public function test_training_terms_are_valid_for_a_training_business(): void
    {
        $provider = [
            ['keyword' => 'dog training classes', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 500]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['service:dog-training-classes']),
        ], [
            'business_name' => 'Bark Academy',
            'category' => 'Dog trainer',
            'services' => [['name' => 'Dog training classes']],
        ]);

        $this->assertContains('dog training classes', collect($result['acquisition_keywords'])->pluck('keyword')->all());
    }

    public function test_romanian_driving_school_training_terms_are_valid(): void
    {
        $provider = [
            ['keyword' => 'cursuri de soferi', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 500]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['service:cursuri-de-soferi']),
        ], [
            'business_name' => 'Școala Auto Rapid',
            'category' => 'Driving school',
            'services' => [['name' => 'Cursuri de soferi']],
        ], language: 'ro', country: 'Romania', locality: 'Iași');

        $this->assertContains('cursuri de soferi', collect($result['acquisition_keywords'])->pluck('keyword')->all());
    }

    public function test_near_me_wording_does_not_bypass_business_relevance(): void
    {
        $provider = [
            ['keyword' => 'plumber near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 1000]],
            ['keyword' => 'dentist near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 5000]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category']),
            $this->record('k2', 'unrelated', 'irrelevant'),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [],
        ]);

        $this->assertSame(['dentist near me'], collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $this->assertNotContains('plumber near me', collect($result['acquisition_keywords'])->pluck('keyword')->all());
    }

    public function test_local_demand_and_support_evidence_influence_priority(): void
    {
        $provider = [
            ['keyword' => 'teeth whitening', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 1000]],
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
        ];
        $localVolumes = [
            ['keyword' => 'dental implants', 'search_volume' => 500],
        ];

        $result = $this->runPortfolio($provider, $localVolumes, [
            $this->record('k1', 'acquisition', 'relevant', ['service:teeth-whitening']),
            $this->record('k2', 'acquisition', 'relevant', ['service:dental-implants']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants'], ['name' => 'Teeth whitening']],
        ]);

        $this->assertSame('dental implants', $result['acquisition_keywords'][0]['keyword']);
        $this->assertSame(500, $result['acquisition_keywords'][0]['search_volume_local']);
        $this->assertSame('local', $result['acquisition_keywords'][0]['demand_scope']);
    }

    public function test_candidate_service_and_informational_are_kept_separate(): void
    {
        $provider = [
            ['keyword' => 'cosmetic dentistry', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 5000]],
            ['keyword' => 'how much does teeth whitening cost', 'search_intent_info' => ['main_intent' => 'informational'], 'keyword_info' => ['search_volume' => 2000]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'candidate_service', 'candidate', [], true),
            $this->record('k2', 'informational', 'relevant', ['service:teeth-whitening']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Teeth whitening']],
        ]);

        $this->assertSame([], $result['acquisition_keywords']);
        $this->assertContains('cosmetic dentistry', collect($result['candidate_services'])->pluck('keyword')->all());
        $this->assertContains('how much does teeth whitening cost', collect($result['informational_topics'])->pluck('keyword')->all());
    }

    public function test_stored_local_demand_survives_ai_reclassification_for_candidate_services(): void
    {
        $service = app(KeywordIntelligenceService::class);
        $method = new ReflectionMethod($service, 'withStoredDemand');

        $portfolios = [
            'candidate_services' => [
                ['keyword' => 'cabinet stomatologic', 'search_volume_local' => null],
                ['keyword' => 'urgente stomatologice', 'search_volume_local' => null],
            ],
        ];
        $stored = [
            'cabinet stomatologic' => ['search_volume_local' => 590, 'search_volume_national' => null],
            'urgente stomatologice' => ['search_volume_local' => 10, 'search_volume_national' => null],
        ];

        $result = $method->invoke($service, $portfolios, $stored);

        $this->assertSame(590, $result['candidate_services'][0]['search_volume_local']);
        $this->assertSame('local', $result['candidate_services'][0]['demand_scope']);
        $this->assertSame(10, $result['candidate_services'][1]['search_volume_local']);
    }

    public function test_own_brand_is_separated_from_acquisition(): void
    {
        $provider = [
            ['keyword' => 'downtown dental', 'search_intent_info' => ['main_intent' => 'navigational'], 'keyword_info' => ['search_volume' => 500]],
            ['keyword' => 'dentist near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 900]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k2', 'acquisition', 'relevant', ['category']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [],
        ]);

        $this->assertContains('downtown dental', collect($result['own_brand_keywords'])->pluck('keyword')->all());
        $this->assertNotContains('downtown dental', collect($result['acquisition_keywords'])->pluck('keyword')->all());
    }

    public function test_available_portfolio_is_cached_and_reused_without_duplicate_provider_calls(): void
    {
        config()->set('services.prospect_intelligence.keyword_cache_enabled', true);
        config()->set('services.prospect_intelligence.keyword_cache_ttl_seconds', 60);
        config()->set('services.ai_brain.enabled', true);
        Cache::flush();
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->where('key', 'local_search')->update([
            'research_cost_total' => 0,
            'research_cost_limit' => 100,
        ]);

        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
        ];
        $business = [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants']],
        ];

        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($provider): void {
            $mock->shouldReceive('keywordIdeasLive')->once()->andReturn(['items' => [['items' => $provider]]]);
            $mock->shouldReceive('keywordSearchVolumeLive')->zeroOrMoreTimes()->andReturn(['items' => []]);
        });
        $this->mock(BudgetGuard::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reserveOperation')->zeroOrMoreTimes()->andReturn(new AiCostReservation);
            $mock->shouldReceive('settleSuccess')->zeroOrMoreTimes();
            $mock->shouldReceive('settleFailure')->zeroOrMoreTimes();
        });
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'chat_completions',
                content: '{}',
                structured: ['rationale' => 'test', 'classifications' => [$this->record('k1', 'acquisition', 'relevant', ['service:dental-implants'])]],
                inputTokens: 100,
                outputTokens: 50,
                durationMs: 1,
                estimatedCost: 0.0001,
            ));
        });

        $first = app(KeywordIntelligenceService::class)->buildPortfolio($business, 'Chicago', 'United States', 'en', 'test-cache', []);
        $second = app(KeywordIntelligenceService::class)->buildPortfolio($business, 'Chicago', 'United States', 'en', 'test-cache', []);

        $this->assertSame('available', $first['status']);
        $this->assertSame($first, $second);

        Cache::flush();
    }

    public function test_city_and_state_variants_collapse_into_one_acquisition_keyword(): void
    {
        $provider = [
            ['keyword' => 'plumber chicago', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 2900]],
            ['keyword' => 'plumber in chicago', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 2900]],
            ['keyword' => 'plumber in chicago il', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 2900]],
            ['keyword' => 'plumber near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 5400]],
            ['keyword' => 'emergency plumber chicago', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 480]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['category', 'address']),
            $this->record('k2', 'acquisition', 'relevant', ['category', 'address']),
            $this->record('k3', 'acquisition', 'relevant', ['category', 'address']),
            $this->record('k4', 'acquisition', 'relevant', ['category', 'address']),
            $this->record('k5', 'acquisition', 'relevant', ['category', 'address']),
        ], [
            'business_name' => 'Downtown Plumbing',
            'category' => 'Plumber',
            'services' => [],
        ]);

        $this->assertSame(
            ['emergency plumber chicago', 'plumber near me', 'plumber chicago'],
            collect($result['acquisition_keywords'])->pluck('keyword')->all(),
        );
        $this->assertSame(
            'duplicate_wording',
            collect($result['rejected_candidates'])->firstWhere('keyword', 'plumber in chicago')['reason'],
        );
    }

    public function test_crowded_classification_set_keeps_generated_local_candidates_first(): void
    {
        $provider = collect(range(1, 45))
            ->map(fn (int $i): array => [
                'keyword' => "provider term {$i} chicago",
                'search_intent_info' => ['main_intent' => 'informational'],
                'keyword_info' => ['search_volume' => 100 + $i],
            ])
            ->all();
        $classifications = [
            $this->record('k1', 'acquisition', 'relevant', ['category'], false, 'local dentist'),
            $this->record('k2', 'acquisition', 'relevant', ['category'], false, 'emergency dentist'),
        ];

        foreach (range(3, 40) as $i) {
            $classifications[] = $this->record('k'.$i, 'unrelated', 'irrelevant');
        }

        $result = $this->runPortfolio($provider, [], $classifications, [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [],
        ], [
            ['query' => 'dentist near me', 'intent' => 'unknown', 'supported_by' => ['category']],
            ['query' => 'emergency dentist near me', 'intent' => 'unknown', 'supported_by' => ['category']],
        ]);

        $keywords = collect($result['acquisition_keywords'])->pluck('keyword')->all();

        $this->assertContains('dentist near me', $keywords);
        $this->assertContains('emergency dentist near me', $keywords);
        $this->assertNotNull(collect($result['research_candidates'])->firstWhere('keyword', 'dentist near me'));
        $this->assertSame(
            [],
            collect($result['rejected_candidates'])
                ->whereIn('keyword', ['dentist near me', 'emergency dentist near me'])
                ->where('reason', 'classification_set_limit')
                ->all(),
        );
    }

    public function test_service_keyword_intelligence_links_keywords_to_confirmed_offerings(): void
    {
        $provider = [
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
            ['keyword' => 'teeth whitening cost', 'search_intent_info' => ['main_intent' => 'informational'], 'keyword_info' => ['search_volume' => 50]],
        ];

        $result = $this->runPortfolio($provider, [], [
            $this->record('k1', 'acquisition', 'relevant', ['service:dental-implants']),
            $this->record('k2', 'informational', 'relevant', ['service:teeth-whitening']),
        ], [
            'business_name' => 'Downtown Dental',
            'category' => 'Dental clinic',
            'services' => [['name' => 'Dental implants'], ['name' => 'Teeth whitening']],
        ]);

        $links = data_get($result, 'service_keyword_intelligence.by_keyword');
        $this->assertSame('dental-implants', $links['dental implants']['service_key'] ?? null);
        $this->assertSame('confirmed_offering', $links['dental implants']['relation'] ?? null);
        $this->assertSame('teeth-whitening', $links['teeth whitening cost']['service_key'] ?? null);
        $this->assertNotEmpty($result['research_candidates']);
    }

    public function test_candidate_service_inventory_is_not_seeded_as_a_confirmed_offering(): void
    {
        $method = new ReflectionMethod(KeywordIntelligenceService::class, 'serviceTerms');
        $terms = $method->invoke(app(KeywordIntelligenceService::class), [
            'business_name' => 'Example Bar',
            'category' => 'Bar',
            'services' => [],
            'service_inventory' => [
                'confirmed_offerings' => [
                    ['name' => 'Draft beer', 'status' => 'existing_appropriate'],
                ],
                'candidate_offerings' => [
                    ['name' => 'Mobile bar', 'status' => 'possible_confirmation'],
                ],
                'services' => [
                    ['name' => 'Draft beer', 'status' => 'existing_appropriate'],
                    ['name' => 'Mobile bar', 'status' => 'possible_confirmation'],
                ],
            ],
        ]);

        $this->assertContains('Draft beer', $terms);
        $this->assertNotContains('Mobile bar', $terms);
    }

    /**
     * @param  array<int, array<string, mixed>>  $provider
     * @param  array<int, array<string, mixed>>  $localVolumes
     * @param  array<int, array<string, mixed>>  $aiClassifications
     * @param  array<string, mixed>  $business
     * @param  array<int, string|array<string, mixed>>  $aiGeneratedQueries
     */
    private function runPortfolio(
        array $provider,
        array $localVolumes,
        array $aiClassifications,
        array $business,
        array $aiGeneratedQueries = [],
        bool $aiEnabled = true,
        string $locality = 'Chicago',
        string $country = 'United States',
        string $language = 'en',
    ): array {
        config()->set('services.ai_brain.enabled', $aiEnabled);
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->where('key', 'local_search')->update([
            'research_cost_total' => 0,
            'research_cost_limit' => 100,
        ]);

        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($provider, $localVolumes): void {
            $mock->shouldReceive('keywordIdeasLive')->once()->andReturn(['items' => [['items' => $provider]]]);
            $mock->shouldReceive('keywordSearchVolumeLive')->zeroOrMoreTimes()->andReturn(['items' => $localVolumes]);
        });

        $this->mock(BudgetGuard::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reserveOperation')->zeroOrMoreTimes()->andReturn(new AiCostReservation);
            $mock->shouldReceive('settleSuccess')->zeroOrMoreTimes();
            $mock->shouldReceive('settleFailure')->zeroOrMoreTimes();
        });
        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use ($aiClassifications): void {
            $mock->shouldReceive('run')->zeroOrMoreTimes()->andReturn(new AiProviderResult(
                provider: 'openai',
                model: 'gpt-6.2-astra',
                protocol: 'responses',
                content: '{}',
                structured: ['rationale' => 'test', 'classifications' => $aiClassifications],
                inputTokens: 100,
                outputTokens: 50,
                durationMs: 1,
                estimatedCost: 0.0001,
            ));
        });

        return app(KeywordIntelligenceService::class)->buildPortfolio(
            $business,
            $locality,
            $country,
            $language,
            'test-portfolio',
            $aiGeneratedQueries,
        );
    }

    /**
     * @param  array<int, string>  $supportedBy
     * @return array<string, mixed>
     */
    private function record(string $id, string $classification, string $relevance, array $supportedBy = [], bool $requiresConfirmation = false, string $need = ''): array
    {
        return [
            'id' => $id,
            'classification' => $classification,
            'relevance' => $relevance,
            'why_it_matters' => 'Test relevance explanation.',
            'supported_by' => $supportedBy,
            'requires_confirmation' => $requiresConfirmation,
            'customer_need' => $need,
        ];
    }
}
