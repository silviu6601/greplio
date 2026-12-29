<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\ContinuousIntelligence\CollectionAuthorization;
use App\Services\ContinuousIntelligence\CollectionPlanner;
use App\Services\ContinuousIntelligence\DataForSeoEvidenceProvider;
use App\Services\ContinuousIntelligence\KeywordLifecycle;
use App\Services\ContinuousIntelligence\ObservationMerge;
use App\Services\ContinuousIntelligence\SearchQuality;
use App\Services\ContinuousIntelligence\SearchDiscovery;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\GeographicRankingScanService;
use Mockery\MockInterface;

/** Provider answers here are deterministic simulations, not observed market data. */
class KeywordLifecycleTest extends FeatureTest
{
    public function test_a_new_search_moves_from_discovery_to_monitoring_without_staying_unmeasured(): void
    {
        config(['services.dataforseo.spending_paused' => false, 'continuous_intelligence.paid_refresh_enabled' => true]);
        $lifecycle = app(KeywordLifecycle::class);
        $observation = $this->observation();
        $observation['discovered'] = [
            ['keyword' => 'drain cleaning', 'volume' => null, 'confirmed' => true, 'quality' => 'credible'],
            ['keyword' => 'sump pump installation', 'volume' => null, 'confirmed' => false, 'quality' => 'credible'],
        ];
        $states = fn (array $o): array => array_column($lifecycle->rows($o), 'state', 'keyword');

        $this->assertSame(['drain cleaning' => 'awaiting_demand', 'sump pump installation' => 'requires_confirmation'], $states($observation));
        $this->assertSame(['new_demand'], array_column(app(CollectionPlanner::class)->plan($observation)['items'], 'kind'));

        $this->mock(DataForSeoClient::class, fn (MockInterface $client) => $client->shouldReceive('keywordSearchVolumeLive')->once()
            ->with(['drain cleaning'], 'Chicago')->andReturn(['items' => [['keyword' => 'drain cleaning', 'search_volume' => 300]]]));
        $this->mock(GeographicRankingScanService::class, function (MockInterface $scans): void {
            $scans->shouldReceive('scan')->once()->andReturn($this->scan('drain cleaning', null));
        });
        $provider = app(DataForSeoEvidenceProvider::class);
        $report = new ProspectReport(['uuid' => 'u', 'address' => 'x', 'business_snapshot' => []]);
        $observation = $provider->collect($report, ['kind' => 'new_demand'], $observation);

        $this->assertSame('awaiting_map', $states($observation)['drain cleaning']);
        $items = app(CollectionPlanner::class)->plan($observation)['items'];
        $this->assertSame(['new_ranking'], array_column($items, 'kind'));
        $this->assertSame(9, $items[0]['points']);

        $observation = $provider->collect($report, $items[0], $observation);

        $this->assertSame('actionable', $states($observation)['drain cleaning']);
        $this->assertSame('customer', collect($observation['demand'])->firstWhere('keyword', 'drain cleaning')['group']);
        // It is now remeasured with the others when stale, and nothing is bought again before then.
        $this->assertSame([], app(CollectionPlanner::class)->plan($observation)['items']);
        $this->travel(31)->days();
        $this->assertContains('drain cleaning', array_column(app(CollectionPlanner::class)->plan($observation)['items'], 'keyword'));
    }

    public function test_an_owner_answer_decides_whether_a_suggested_search_is_measured(): void
    {
        $observation = $this->observation();
        $observation['discovered'] = [['keyword' => 'sump pump installation', 'volume' => 90, 'confirmed' => false, 'quality' => 'credible']];

        $this->assertSame(['sump pump installation'], app(KeywordLifecycle::class)->awaitingMap([...$observation, 'confirmed' => ['sump pump installation']]));
        $this->assertSame('rejected', app(KeywordLifecycle::class)->rows([...$observation, 'declined' => ['sump pump installation']])[0]['state']);
        $this->assertSame([], app(KeywordLifecycle::class)->awaitingMap($observation));
    }

    public function test_demand_that_may_belong_to_another_trade_is_never_assigned(): void
    {
        $quality = app(SearchQuality::class);
        $garage = ['business' => ['categories' => ['Auto repair shop'], 'vertical' => 'automotive']];
        $music = ['business' => ['categories' => ['Guitar store'], 'vertical' => 'retail']];
        $heating = ['business' => ['categories' => ['HVAC contractor'], 'vertical' => 'home_services']];

        foreach (['ac installation', 'air conditioning repair', 'a c installation and repair near me', 'furnace repair'] as $keyword) {
            $this->assertNotNull($quality->ambiguity($keyword, $garage), $keyword);
        }
        $this->assertNull($quality->ambiguity('car ac repair near me', $garage));
        $this->assertNull($quality->ambiguity('air conditioning repair', $heating));
        $this->assertNotNull($quality->ambiguity('guitar tuner', $music));
        $this->assertNull($quality->ambiguity('guitar tuner pedal', $music));
        $this->assertSame(SearchQuality::REJECTED, $quality->of('guitar chords', $music));
        $this->assertSame('installation', $quality->intent('ac installation', $garage));
        $this->assertSame('product', $quality->intent('acoustic guitar', $music));

        $observation = [...$this->observation(), ...$garage];
        $observation['discovered'] = [['keyword' => 'air conditioning repair', 'volume' => 1000, 'confirmed' => true, 'quality' => 'uncertain']];
        $this->assertSame('discovered', app(KeywordLifecycle::class)->rows($observation)[0]['state']);
        $this->assertSame([], app(KeywordLifecycle::class)->awaitingMap($observation));
    }

    public function test_the_newest_reading_of_each_part_wins_so_nothing_is_bought_twice(): void
    {
        $old = $this->observation();
        $old['observed_at'] = '2026-12-20T00:00:00+00:00';
        $old['competitors'] = ['r' => ['name' => 'Rival', 'rating' => null, 'reviews' => null, 'hours' => null, 'sources' => []]];
        $bought = $old;
        $bought['observed_at'] = '2026-12-10T00:00:00+00:00';
        $bought['competitors']['r'] = ['name' => 'Rival', 'rating' => 4.7, 'reviews' => 10, 'hours' => ['monday' => 'closed'], 'sources' => ['hours' => ['at' => '2026-12-28T00:00:00+00:00', 'source' => 'provider']]];
        $bought['discovered'] = [['keyword' => 'drain cleaning', 'measured_at' => '2026-12-28T00:00:00+00:00']];

        $merged = app(ObservationMerge::class)->of([$old, $bought]);

        $this->assertSame(['monday' => 'closed'], $merged['competitors']['r']['hours']);
        $this->assertSame(10, $merged['competitors']['r']['reviews']);
        $this->assertSame('drain cleaning', $merged['discovered'][0]['keyword']);
    }

    public function test_an_authorized_run_renews_only_the_approved_requests(): void
    {
        $observation = $this->observation();
        $observation['competitors'] = ['r1' => ['name' => 'One', 'website' => 'https://one.test', 'sources' => []], 'r2' => ['name' => 'Two', 'website' => null, 'sources' => []]];
        app(CollectionAuthorization::class)->grant('own', ['emergency plumber'], 1);

        $items = app(CollectionPlanner::class)->plan($observation)['items'];

        $this->assertSame(['ranking', 'profile', 'competitor_listing', 'competitor_posts'], array_column($items, 'kind'));
        app(CollectionAuthorization::class)->revoke();
        $this->assertNotContains('ranking', array_column(app(CollectionPlanner::class)->plan($observation)['items'], 'kind'));
    }

    public function test_vehicle_parts_and_repairs_are_not_read_as_home_heating_or_online_tools(): void
    {
        $quality = app(SearchQuality::class);
        foreach (['Transmission shop', 'Muffler shop', 'Auto repair shop'] as $category) {
            foreach (['catalytic converter replacement', 'torque converter repair', 'heater core replacement'] as $keyword) {
                $this->assertNull($quality->ambiguity($keyword, ['business' => ['categories' => [$category], 'vertical' => 'automotive']]), "{$category}: {$keyword}");
            }
        }
    }

    public function test_a_confirmed_report_search_gets_its_demand_once(): void
    {
        config(['services.dataforseo.spending_paused' => false, 'continuous_intelligence.paid_refresh_enabled' => true]);
        $observation = [...$this->observation(), 'confirmed' => ['sump pump installation']];
        $observation['demand'][] = ['keyword' => 'sump pump installation', 'volume' => null, 'group' => 'confirm'];
        $this->assertSame(['sump pump installation'], app(KeywordLifecycle::class)->awaitingDemand($observation));
        $this->mock(DataForSeoClient::class, fn (MockInterface $client) => $client->shouldReceive('keywordSearchVolumeLive')->once()->andReturn(['items' => []]));

        $after = app(DataForSeoEvidenceProvider::class)->collect(new ProspectReport(['uuid' => 'u']), ['kind' => 'new_demand'], $observation);

        $this->assertSame([], app(KeywordLifecycle::class)->awaitingDemand($after));
        $this->travel(31)->days();
        $this->assertSame([], app(KeywordLifecycle::class)->awaitingDemand(app(ObservationMerge::class)->of([$observation, $after])));
    }

    public function test_a_search_with_an_open_question_is_neither_checked_nor_bought(): void
    {
        $observation = $this->observation();
        $observation['website_services'] = [['name' => 'Crown replacement', 'quote' => null, 'url' => null]];
        $observation['discovered'] = [['keyword' => 'crown replacement', 'volume' => null, 'confirmed' => true, 'quality' => 'credible']];

        $this->assertSame('requires_confirmation', app(KeywordLifecycle::class)->rows($observation)[0]['state']);
        $this->assertSame([], app(KeywordLifecycle::class)->awaitingDemand($observation));
        $this->assertSame(['crown replacement'], app(KeywordLifecycle::class)->awaitingDemand([...$observation, 'confirmed' => ['Crown replacement']]));
    }

    public function test_an_approved_run_does_not_buy_again_what_it_already_read(): void
    {
        $observation = $this->observation();
        $observation['competitors'] = ['r1' => ['name' => 'One', 'website' => null, 'sources' => []]];
        $started = now()->subMinute()->toIso8601String();
        $observation['competitors']['r1']['sources']['hours'] = ['at' => now()->toIso8601String()];
        $this->travel(2)->days();
        app(CollectionAuthorization::class)->grant('own', ['emergency plumber'], 1, $started);

        $this->assertSame(['competitor_posts'], array_column(app(CollectionAuthorization::class)->items($observation), 'kind'));
    }

    public function test_periodic_demand_refresh_excludes_declined_unconfirmed_and_non_customer_searches(): void
    {
        $observation = $this->observation();
        $observation['declined'] = ['water heater installation'];
        $observation['demand_at'] = now()->subDays(100)->toIso8601String();
        $observation['discovered'] = [
            ['keyword' => 'drain cleaning', 'volume' => null, 'confirmed' => true, 'quality' => 'credible'],
            ['keyword' => 'water heater installation near me', 'volume' => 80, 'confirmed' => true, 'quality' => 'credible'],
            ['keyword' => 'sump pump installation', 'volume' => null, 'confirmed' => false, 'quality' => 'credible'],
            ['keyword' => 'plumber jobs near me', 'volume' => 1000, 'confirmed' => true, 'quality' => 'credible'],
        ];
        $eligible = ['emergency plumber', 'drain cleaning'];
        $this->assertSame($eligible, app(KeywordLifecycle::class)->refreshableDemand($observation));
        $item = collect(app(CollectionPlanner::class)->plan($observation)['items'])->firstWhere('kind', 'demand');
        $this->assertSame(2, $item['keywords']);
        $this->mock(DataForSeoClient::class, fn (MockInterface $client) => $client->shouldReceive('keywordSearchVolumeLive')->once()
            ->with($eligible, 'Chicago')->andReturn(['items' => [['keyword' => 'drain cleaning', 'search_volume' => 0]]]));

        $result = app(DataForSeoEvidenceProvider::class)->collect(new ProspectReport(['uuid' => 'u']), $item, $observation);

        $this->assertNull($result['demand'][0]['volume'], 'A missing refresh must not be reported as a fresh estimate.');
        $this->assertSame(0, $result['discovered'][0]['volume']);
        $this->assertSame(80, $result['discovered'][1]['volume'], 'A declined search was not refreshed.');
        $this->assertArrayNotHasKey('demand_checked_at', $result['discovered'][1]);
        $this->assertArrayNotHasKey('demand_checked_at', $result['discovered'][2]);
        $this->assertArrayNotHasKey('demand_checked_at', $result['discovered'][3]);
    }

    public function test_measured_volume_cannot_make_an_irrelevant_search_a_recommendation(): void
    {
        $observation = $this->observation();
        $observation['discovered'] = [
            ['keyword' => 'plumber jobs near me', 'volume' => 900, 'confirmed' => true],
            ['keyword' => 'guitar strings', 'volume' => 1000, 'confirmed' => true],
            ['keyword' => 'emergency plumbing repair', 'volume' => 100, 'confirmed' => true],
        ];

        $classified = app(SearchDiscovery::class)->classify($observation)['discovered'];

        $this->assertSame(['guitar strings', 'emergency plumbing repair'], array_column($classified, 'keyword'));
        $this->assertSame(['uncertain', 'credible'], array_column($classified, 'quality'));
        $this->assertSame('rejected', app(SearchQuality::class)->of('plumber jobs near me', $observation));
    }

    public function test_missing_demand_zero_and_failed_map_measurements_have_different_states(): void
    {
        $observation = $this->observation();
        $now = now()->toIso8601String();
        $observation['discovered'] = [
            ['keyword' => 'drain cleaning', 'volume' => null, 'confirmed' => true, 'demand_checked_at' => $now],
            ['keyword' => 'burst pipe repair', 'volume' => 0, 'confirmed' => true, 'demand_checked_at' => $now],
            ['keyword' => 'leak detection', 'volume' => 90, 'confirmed' => true, 'demand_checked_at' => $now],
        ];
        $scan = $this->scan('leak detection', null);
        $scan['points'] = array_map(fn (array $point): array => [...$point, 'status' => 'provider_failure'], $scan['points']);
        $observation['ranking']['leak detection'] = $scan;

        $states = array_column(app(KeywordLifecycle::class)->rows($observation), 'state', 'keyword');
        $this->assertSame(['drain cleaning' => 'demand_unavailable', 'burst pipe repair' => 'measured', 'leak detection' => 'map_unavailable'], $states);
        $this->assertSame([], app(KeywordLifecycle::class)->awaitingMap($observation));
    }

    public function test_a_declined_service_cannot_remain_actionable_after_a_previous_scan(): void
    {
        $observation = $this->observation();
        $keyword = 'water heater installation near me';
        $observation['discovered'] = [['keyword' => $keyword, 'volume' => 90, 'confirmed' => true]];
        $observation['demand'][] = ['keyword' => $keyword, 'volume' => 90, 'group' => 'customer'];
        $observation['ranking'][$keyword] = $this->scan($keyword, 5);
        $observation['declined'] = ['water heater installation'];

        $this->assertSame('rejected', app(KeywordLifecycle::class)->rows($observation)[0]['state']);
        $this->assertNotContains($keyword, app(KeywordLifecycle::class)->refreshableDemand($observation));
        $this->travel(100)->days();
        $this->assertNotContains($keyword, array_column(app(CollectionPlanner::class)->plan($observation)['items'], 'keyword'));
    }

    private function scan(string $keyword, ?int $position): array
    {
        $points = array_map(fn (int $i): array => ['row' => intdiv($i, 3), 'column' => $i % 3, 'lat' => 41.8, 'lng' => -87.6, 'position' => $position, 'status' => 'observed'], range(0, 8));

        return ['keyword' => $keyword, 'observed_at' => now()->toIso8601String(), 'radius_meters' => 5000, 'grid' => ['rows' => 3, 'columns' => 3],
            'configuration' => ['latitude' => 41.8, 'longitude' => -87.6, 'language' => 'en', 'country' => 'US'], 'points' => $points, 'competitors' => []];
    }

    private function observation(): array
    {
        $now = now()->toIso8601String();

        return ['observed_at' => $now, 'demand_at' => $now, 'profile_at' => $now, 'city' => 'Chicago', 'history' => [], 'unavailable' => [], 'competitors' => [],
            'business' => ['place_id' => 'own', 'host' => null, 'own_names' => [], 'direct_categories' => [], 'categories' => ['Plumber'], 'vertical' => 'home_services'],
            'demand' => [['keyword' => 'emergency plumber', 'volume' => 500, 'group' => 'customer']],
            'ranking' => ['emergency plumber' => $this->scan('emergency plumber', 2)]];
    }
}
