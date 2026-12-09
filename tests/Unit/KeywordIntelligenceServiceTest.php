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
use Mockery\MockInterface;
use Tests\TestCase;

class KeywordIntelligenceServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_portfolio_seeds_include_verified_additional_categories_without_locality(): void
    {
        config()->set('services.ai_brain.enabled', false);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('keywordIdeasLive')
                ->once()
                ->withArgs(function (array $seeds): bool {
                    return $seeds === ['Restaurant', 'Pizza restaurant', 'Italian restaurant']
                        && ! str_contains(strtolower(implode(' ', $seeds)), 'chicago');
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

    public function test_deterministic_fallback_never_promotes_any_candidate_to_acquisition(): void
    {
        config()->set('services.ai_brain.enabled', false);
        config()->set('services.prospect_intelligence.keyword_portfolio_limit', 10);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('keywordIdeasLive')->once()->andReturn([
                'items' => [[
                    'items' => [
                        ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 165000]],
                        ['keyword' => 'dentist near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 1830000]],
                        ['keyword' => 'delta dental login', 'search_intent_info' => ['main_intent' => 'navigational'], 'keyword_info' => ['search_volume' => 135000]],
                        ['keyword' => 'dentist jobs', 'search_intent_info' => ['main_intent' => 'informational'], 'keyword_info' => ['search_volume' => 5000]],
                    ],
                ]],
            ]);
            $mock->shouldReceive('keywordSearchVolumeLive')->zeroOrMoreTimes()->andReturn(['items' => []]);
        });

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => [['name' => 'Dental implants']]],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $this->assertSame([], $result['acquisition_keywords']);
        $this->assertSame([], $result['keywords']);
        $this->assertContains('dentist near me', collect($result['rejected_candidates'])->pluck('keyword')->all());
    }

    public function test_ai_classification_removes_competitor_brands_and_products(): void
    {
        $provider = [
            ['keyword' => 'coffee shop near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 74000]],
            ['keyword' => '7 brew coffee near me', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 900000]],
            ['keyword' => 'espresso machine', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 368000]],
            ['keyword' => 'coffee maker', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 201000]],
        ];

        $this->mockProviderAndAi($provider, [], [
            '7 brew coffee near me' => $this->classification('competitor_brand', 'irrelevant'),
            'espresso machine' => $this->classification('product', 'irrelevant'),
            'coffee maker' => $this->classification('product', 'irrelevant'),
            'coffee shop near me' => $this->classification('acquisition', 'relevant', ['category']),
        ]);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Blue Bottle Coffee', 'category' => 'Coffee shop', 'services' => []],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $this->assertSame(['coffee shop near me'], collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $this->assertContains('7 brew coffee near me', collect($result['competitor_brand_keywords'])->pluck('keyword')->all());
        $this->assertNotContains('7 brew coffee near me', collect($result['acquisition_keywords'])->pluck('keyword')->all());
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

        $semantic = array_values(array_filter($provider, fn (array $item): bool => ! in_array($item['keyword'], ['plumbing apprenticeship', 'plumbing reddit'], true)));
        $this->mockProviderAndAi($provider, [], [
            'plumbing supply' => $this->classification('product', 'irrelevant'),
            'plumbing services' => $this->classification('acquisition', 'relevant', ['service']),
            'furnace repair' => $this->classification('acquisition', 'relevant', ['service']),
            'air conditioning repair' => $this->classification('acquisition', 'relevant', ['service']),
        ], $semantic);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            [
                'business_name' => 'Deljo Heating, Cooling & Plumbing',
                'category' => 'Heating contractor',
                'services' => [['name' => 'Furnace repair'], ['name' => 'Air conditioning repair'], ['name' => 'Plumbing']],
            ],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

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

    public function test_near_me_wording_does_not_bypass_business_relevance(): void
    {
        $provider = [
            ['keyword' => 'plumber near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 1000]],
            ['keyword' => 'dentist near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 5000]],
        ];

        $this->mockProviderAndAi($provider, [], [
            'dentist near me' => $this->classification('acquisition', 'relevant', ['category']),
            'plumber near me' => $this->classification('unrelated', 'irrelevant'),
        ]);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => []],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $this->assertSame(['dentist near me'], collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $this->assertNotContains('plumber near me', collect($result['acquisition_keywords'])->pluck('keyword')->all());
    }

    public function test_ai_missing_classification_never_silently_approves(): void
    {
        $provider = [
            ['keyword' => 'dental cleaning', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 200]],
            ['keyword' => 'dental implants', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 100]],
        ];

        $this->mockProviderAndAi($provider, [], [
            'dental cleaning' => $this->classification('acquisition', 'relevant', ['service']),
        ], null, ['dental implants']);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => [['name' => 'Dental implants']]],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $this->assertSame(['dental cleaning'], collect($result['acquisition_keywords'])->pluck('keyword')->all());
        $missing = collect($result['rejected_candidates'])->firstWhere('keyword', 'dental implants');
        $this->assertNotNull($missing);
        $this->assertSame('ai_classification_missing', $missing['reason']);
    }

    public function test_missing_demand_remains_unavailable(): void
    {
        $provider = [
            ['keyword' => 'emergency dentist', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => null]],
        ];

        $this->mockProviderAndAi($provider, [], [
            'emergency dentist' => $this->classification('acquisition', 'relevant', ['service']),
        ]);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => [['name' => 'Emergency dentistry']]],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $keyword = $result['acquisition_keywords'][0];
        $this->assertNull($keyword['search_volume_national']);
        $this->assertNull($keyword['search_volume_local']);
        $this->assertSame('unavailable', $keyword['demand_scope']);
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

        $this->mockProviderAndAi($provider, $localVolumes, [
            'teeth whitening' => $this->classification('acquisition', 'relevant', ['service']),
            'dental implants' => $this->classification('acquisition', 'relevant', ['service']),
        ]);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => [['name' => 'Dental implants'], ['name' => 'Teeth whitening']]],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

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

        $this->mockProviderAndAi($provider, [], [
            'cosmetic dentistry' => $this->classification('candidate_service', 'candidate', [], true),
            'how much does teeth whitening cost' => $this->classification('informational', 'relevant', ['service']),
        ]);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => [['name' => 'Teeth whitening']]],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $this->assertSame([], $result['acquisition_keywords']);
        $this->assertContains('cosmetic dentistry', collect($result['candidate_services'])->pluck('keyword')->all());
        $this->assertContains('how much does teeth whitening cost', collect($result['informational_topics'])->pluck('keyword')->all());
    }

    public function test_own_brand_is_separated_from_acquisition(): void
    {
        $provider = [
            ['keyword' => 'downtown dental', 'search_intent_info' => ['main_intent' => 'navigational'], 'keyword_info' => ['search_volume' => 500]],
            ['keyword' => 'dentist near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 900]],
        ];

        $this->mockProviderAndAi($provider, [], [
            'dentist near me' => $this->classification('acquisition', 'relevant', ['category']),
        ]);

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => []],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $this->assertContains('downtown dental', collect($result['own_brand_keywords'])->pluck('keyword')->all());
        $this->assertNotContains('downtown dental', collect($result['acquisition_keywords'])->pluck('keyword')->all());
    }

    /**
     * @param  array<int, array<string, mixed>>  $provider
     * @param  array<int, array<string, mixed>>  $localVolumes
     * @param  array<string, array<string, mixed>>  $keywordClass
     * @param  array<int, array<string, mixed>>|null  $semanticOverride
     */
    private function mockProviderAndAi(
        array $provider,
        array $localVolumes,
        array $keywordClass,
        ?array $semanticOverride = null,
        array $omitKeywords = [],
    ): void {
        config()->set('services.ai_brain.enabled', true);
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->where('key', 'local_search')->update([
            'research_cost_total' => 0,
            'research_cost_limit' => 100,
        ]);

        $this->mock(DataForSeoClient::class, function (MockInterface $mock) use ($provider, $localVolumes): void {
            $mock->shouldReceive('keywordIdeasLive')->once()->andReturn(['items' => [['items' => $provider]]]);
            $mock->shouldReceive('keywordSearchVolumeLive')->zeroOrMoreTimes()->andReturn(['items' => $localVolumes]);
        });

        $semantic = $semanticOverride ?? $provider;
        $ordered = collect($semantic)
            ->sortByDesc(fn (array $item): int => (int) ($item['keyword_info']['search_volume'] ?? 0))
            ->values()
            ->all();
        $classifications = [];

        foreach ($ordered as $index => $item) {
            if (in_array($item['keyword'], $omitKeywords, true)) {
                continue;
            }

            $class = $keywordClass[$item['keyword']] ?? $this->classification('unrelated', 'irrelevant');
            $classifications[] = ['id' => 'k'.($index + 1), ...$class];
        }

        $this->mock(BudgetGuard::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reserveOperation')->once()->andReturn(new AiCostReservation);
            $mock->shouldReceive('settleSuccess')->once();
            $mock->shouldReceive('settleFailure')->zeroOrMoreTimes();
        });
        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use ($classifications): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'openai',
                model: 'gpt-6.2-astra',
                protocol: 'responses',
                content: '{}',
                structured: ['rationale' => 'test', 'classifications' => $classifications],
                inputTokens: 100,
                outputTokens: 50,
                durationMs: 1,
                estimatedCost: 0.0001,
            ));
        });
    }

    /**
     * @param  array<int, string>  $supportedBy
     * @return array<string, mixed>
     */
    private function classification(string $classification, string $relevance, array $supportedBy = [], bool $requiresConfirmation = false): array
    {
        return [
            'classification' => $classification,
            'relevance' => $relevance,
            'why_it_matters' => 'Test relevance explanation.',
            'supported_by' => $supportedBy,
            'requires_confirmation' => $requiresConfirmation,
        ];
    }
}
