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

    public function test_portfolio_seeds_use_verified_category_and_services_without_locality(): void
    {
        config()->set('services.ai_brain.enabled', false);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('keywordIdeasLive')
                ->once()
                ->withArgs(function (array $seeds): bool {
                    return $seeds === ['Dental clinic', 'Dental implants', 'Teeth whitening']
                        && ! str_contains(strtolower(implode(' ', $seeds)), 'chicago');
                })
                ->andReturn(['items' => [['items' => []]]]);
        });

        app(KeywordIntelligenceService::class)->buildPortfolio(
            [
                'business_name' => 'Downtown Dental',
                'category' => 'Dental clinic',
                'services' => [
                    ['name' => 'Dental implants'],
                    ['name' => 'Teeth whitening'],
                ],
            ],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );
    }

    public function test_deterministic_fallback_filters_irrelevant_candidates(): void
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
                        ['keyword' => 'espresso machine', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 368000], 'keyword_properties' => ['is_another_language' => true]],
                    ],
                ]],
            ]);
            $mock->shouldReceive('keywordSearchVolumeLive')->once()->andReturn([
                'items' => [
                    ['keyword' => 'dental implants', 'search_volume' => 320],
                    ['keyword' => 'dentist near me', 'search_volume' => 2400],
                ],
            ]);
        });

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Downtown Dental', 'category' => 'Dental clinic', 'services' => [['name' => 'Dental implants']]],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $keywords = collect($result['keywords'])->pluck('keyword')->all();
        $this->assertContains('dentist near me', $keywords);
        $this->assertContains('dental implants', $keywords);
        $this->assertNotContains('delta dental login', $keywords);
        $this->assertNotContains('dentist jobs', $keywords);
        $this->assertNotContains('espresso machine', $keywords);
        $this->assertSame(320, collect($result['keywords'])->firstWhere('keyword', 'dental implants')['search_volume_local']);
    }

    public function test_ai_classification_removes_competitor_brands_and_products(): void
    {
        config()->set('services.ai_brain.enabled', true);
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->update(['research_cost_total' => 0]);
        $this->mock(DataForSeoClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('keywordIdeasLive')->once()->andReturn([
                'items' => [[
                    'items' => [
                        ['keyword' => 'coffee shop near me', 'search_intent_info' => ['main_intent' => 'commercial'], 'keyword_info' => ['search_volume' => 74000]],
                        ['keyword' => 'dutch bros coffee', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 2240000]],
                        ['keyword' => 'espresso machine', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 368000]],
                        ['keyword' => 'coffee maker', 'search_intent_info' => ['main_intent' => 'transactional'], 'keyword_info' => ['search_volume' => 201000]],
                    ],
                ]],
            ]);
            $mock->shouldReceive('keywordSearchVolumeLive')->once()->andReturn(['items' => []]);
        });
        $this->mock(BudgetGuard::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reserve')->once()->andReturn(new AiCostReservation);
            $mock->shouldReceive('settleSuccess')->once();
            $mock->shouldReceive('settleFailure')->zeroOrMoreTimes();
        });
        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'rationale' => 'Only the local coffee-shop search is acquisition intent.',
                    'classifications' => [
                        ['keyword' => 'coffee shop near me', 'classification' => 'acquisition', 'relevance' => 'relevant', 'why_it_matters' => 'Customers looking for a nearby coffee shop.', 'supported_by' => ['category'], 'requires_confirmation' => false],
                        ['keyword' => 'dutch bros coffee', 'classification' => 'competitor_brand', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false],
                        ['keyword' => 'espresso machine', 'classification' => 'product', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false],
                        ['keyword' => 'coffee maker', 'classification' => 'product', 'relevance' => 'irrelevant', 'why_it_matters' => '', 'supported_by' => [], 'requires_confirmation' => false],
                    ],
                ],
                inputTokens: 20,
                outputTokens: 10,
                durationMs: 1,
                estimatedCost: 0.000001,
            ));
        });

        $result = app(KeywordIntelligenceService::class)->buildPortfolio(
            ['business_name' => 'Blue Bottle Coffee', 'category' => 'Coffee shop', 'services' => []],
            'Chicago',
            'United States',
            'en',
            'test-portfolio',
        );

        $keywords = collect($result['keywords'])->pluck('keyword')->all();
        $this->assertContains('coffee shop near me', $keywords);
        $this->assertNotContains('dutch bros coffee', $keywords);
        $this->assertNotContains('espresso machine', $keywords);
        $this->assertNotContains('coffee maker', $keywords);
    }
}
