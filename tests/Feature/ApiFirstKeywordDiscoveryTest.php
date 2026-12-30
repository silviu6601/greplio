<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GrowthReport\GrowthReportCollector;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use App\Services\Prospects\ProspectBudgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

class ApiFirstKeywordDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('growth_reports');
        config(['growth_report.enabled' => true]);
    }

    public function test_authorized_keyword_endpoints_feed_discovery_with_sources(): void
    {
        $client = $this->mock(DataForSeoClient::class);
        $client->shouldReceive('keywordsForKeywordsLive')->once()->andReturn([
            'items' => [['keyword' => 'cabinet stomatologic', 'search_volume' => 320]],
            'cost_usd' => 0.01,
        ]);
        $client->shouldReceive('autocompleteLive')->once()->andReturn([
            'items' => [['suggestion' => 'cabinet stomatologic iasi'], ['suggestion' => 'stomatologie copii']],
            'cost_usd' => 0.002,
        ]);
        $client->shouldReceive('keywordsForSiteLive')->once()->andReturn([
            'items' => [['keyword' => 'manage hosting'], ['keyword' => 'clinica stomatologica preturi']],
            'cost_usd' => 0.01,
        ]);

        $collector = $this->collector($client);
        $report = new ProspectReport(['uuid' => (string) Str::uuid()]);
        $method = new ReflectionMethod(GrowthReportCollector::class, 'apiKeywordDiscovery');

        $rows = $method->invoke($collector, $report, ['category' => 'Dental clinic', 'website' => 'https://dentalpostify.com'], [], 'Iasi', 'Romania', 'ro', null, false);

        $byKeyword = collect($rows)->keyBy('keyword');
        $this->assertSame('keywords_for_keywords', $byKeyword->get('cabinet stomatologic')['source']);
        $this->assertSame('autocomplete', $byKeyword->get('cabinet stomatologic iasi')['source']);
        $this->assertSame('keywords_for_site', $byKeyword->get('clinica stomatologica preturi')['source']);
        $this->assertNull($byKeyword->get('manage hosting'));
        foreach ($rows as $row) {
            $this->assertFalse($row['confirmed']);
        }
    }

    public function test_competitor_categories_and_services_become_unconfirmed_seeds(): void
    {
        $client = $this->mock(DataForSeoClient::class);
        $client->shouldReceive('googleMapsLiveAdvanced')->andReturn([
            'items' => [['items' => [['title' => 'Clinica Dentara X', 'place_id' => 'p-1', 'category' => 'Dentist', 'website' => 'https://x.ro']]]],
            'cost_usd' => 0.002,
        ]);
        $client->shouldReceive('businessInfoByIdentityLive')->andReturn([
            'items' => [['items' => [[
                'category' => 'Dentist',
                'additional_categories' => ['Orthodontist'],
                'services' => [['title' => 'Implant dentar'], ['title' => 'Albire dentara']],
            ]]]],
            'cost_usd' => 0.0054,
        ]);

        $collector = $this->collector($client);
        $report = new ProspectReport(['uuid' => (string) Str::uuid(), 'place_id' => 'own-place']);
        $method = new ReflectionMethod(GrowthReportCollector::class, 'competitorEvidence');

        $competitors = $method->invoke($collector, $report, ['category' => 'Dental clinic'], 'Iasi', 'Romania', 'ro', false);

        $this->assertCount(1, $competitors);
        $this->assertContains('Orthodontist', $competitors[0]['categories']);
        $this->assertContains('Implant dentar', $competitors[0]['services']);

        $terms = (new ReflectionMethod(GrowthReportCollector::class, 'competitorTerms'))->invoke($collector, $competitors);
        $sources = array_values(array_unique(array_column($terms, 'source')));
        sort($sources);
        $this->assertSame(['competitor_category', 'competitor_service'], $sources);
        foreach ($terms as $term) {
            $this->assertFalse($term['confirmed']);
        }
    }

    private function collector(DataForSeoClient $client): GrowthReportCollector
    {
        $budgets = $this->mock(ProspectBudgetService::class, fn ($mock) => $mock->shouldIgnoreMissing());

        return new GrowthReportCollector(app(GrowthReportStore::class), $client, $budgets, app(ProfileScoreEvidence::class));
    }
}
