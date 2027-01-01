<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\ContinuousIntelligence\CollectionAuthorization;
use App\Services\ContinuousIntelligence\CollectionPlanner;
use App\Services\ContinuousIntelligence\DataForSeoEvidenceProvider;
use App\Services\ContinuousIntelligence\KeywordLifecycle;
use App\Services\ContinuousIntelligence\ObservationMerge;
use App\Services\ContinuousIntelligence\SearchQuality;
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
            ->with(['drain cleaning'], 'Chicago', 'United States', 'en')->andReturn(['items' => [['keyword' => 'drain cleaning', 'search_volume' => 300]]]));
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

    public function test_an_absent_demand_result_is_not_marked_measured(): void
    {
        config(['services.dataforseo.spending_paused' => false, 'continuous_intelligence.paid_refresh_enabled' => true]);
        $observation = [...$this->observation(), 'confirmed' => ['sump pump installation']];
        $observation['demand'][] = ['keyword' => 'sump pump installation', 'volume' => null, 'group' => 'confirm'];
        $this->assertSame(['sump pump installation'], app(KeywordLifecycle::class)->awaitingDemand($observation));
        $this->mock(DataForSeoClient::class, fn (MockInterface $client) => $client->shouldReceive('keywordSearchVolumeLive')->once()->andReturn(['items' => []]));

        $after = app(DataForSeoEvidenceProvider::class)->collect(new ProspectReport(['uuid' => 'u']), ['kind' => 'new_demand'], $observation);

        // The provider returned no row: the keyword is missing, never "successfully measured".
        $this->assertSame(['sump pump installation'], app(KeywordLifecycle::class)->awaitingDemand($after));
        $row = collect($after['demand'])->firstWhere('keyword', 'sump pump installation');
        $this->assertNull($row['volume']);
        $this->assertSame('missing', $row['demand_status']);
        $this->assertArrayNotHasKey('demand_checked_at', $row);
        $this->assertNull($after['discovered_demand_at'] ?? null);

        // A later pass still asks for it rather than treating the earlier attempt as success.
        $this->travel(31)->days();
        $this->assertSame(['sump pump installation'], app(KeywordLifecycle::class)->awaitingDemand(app(ObservationMerge::class)->of([$observation, $after])));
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

    public function test_a_pending_ranking_measurement_is_recollected_and_cleared_after_completion(): void
    {
        config(['services.dataforseo.spending_paused' => false, 'continuous_intelligence.paid_refresh_enabled' => true]);
        $observation = $this->observation();
        $observation['ranking']['drain cleaning'] = $this->scan('drain cleaning', null);
        $observation['pending_measurements'] = ['drain cleaning' => ['kind' => 'ranking', 'since' => now()->toIso8601String()]];
        $observation['baseline_keywords'][] = 'drain cleaning';

        $items = app(CollectionPlanner::class)->plan($observation)['items'];
        $this->assertSame('ranking', collect($items)->firstWhere('keyword', 'drain cleaning')['kind']);

        $this->mock(GeographicRankingScanService::class, fn (MockInterface $scans) => $scans->shouldReceive('scan')->once()
            ->andReturn($this->scan('drain cleaning', 2)));
        $after = app(DataForSeoEvidenceProvider::class)->collect(
            new ProspectReport(['uuid' => 'u', 'address' => 'x', 'business_snapshot' => []]),
            ['kind' => 'ranking', 'keyword' => 'drain cleaning'],
            $observation,
        );

        $this->assertArrayNotHasKey('drain cleaning', $after['pending_measurements']);
    }

    public function test_a_pending_first_measurement_of_a_new_keyword_stays_planned(): void
    {
        $observation = $this->observation();
        $observation['pending_measurements'] = ['new drain service' => ['kind' => 'new_ranking', 'since' => now()->toIso8601String()]];

        $item = collect(app(CollectionPlanner::class)->plan($observation)['items'])->firstWhere('keyword', 'new drain service');

        $this->assertNotNull($item);
        $this->assertSame('new_ranking', $item['kind']);
        $this->assertSame(9, $item['points']);
    }

    public function test_a_cleared_pending_measurement_is_not_resurrected_by_an_older_reading(): void
    {
        $new = $this->observation();
        $new['observed_at'] = '2026-12-30T00:00:00+00:00';
        $new['pending_measurements'] = [];
        $old = $this->observation();
        $old['observed_at'] = '2026-12-29T00:00:00+00:00';
        $old['pending_measurements'] = ['drain cleaning' => ['kind' => 'ranking']];

        $merged = app(ObservationMerge::class)->of([$old, $new]);

        $this->assertSame([], $merged['pending_measurements']);
    }

    public function test_an_all_unavailable_scan_never_advances_ranking_freshness(): void
    {
        $observation = $this->observation();
        $observation['ranking'] = ['drain cleaning' => [
            'keyword' => 'drain cleaning',
            'observed_at' => '2026-12-31T16:30:09+00:00',
            'radius_meters' => 5000,
            'grid' => ['rows' => 3, 'columns' => 3],
            'configuration' => ['latitude' => 41.8, 'longitude' => -87.6, 'language' => 'en', 'country' => 'US'],
            'points' => array_fill(0, 9, ['status' => 'provider_failure', 'position' => null]),
            'competitors' => [],
        ]];

        $plan = app(CollectionPlanner::class)->plan($observation);

        $this->assertNull($plan['freshness']['ranking']['observed_at'] ?? null);
        // The failed attempt is never marked measured, but it is also never made permanently
        // ineligible: it is re-planned so a completed provider task can be collected for free.
        $retry = collect($plan['items'])->firstWhere('keyword', 'drain cleaning');
        $this->assertNotNull($retry);
        $this->assertSame('ranking', $retry['kind']);
        $this->assertTrue($retry['retry_failed'] ?? false);
    }

    public function test_a_newer_unavailable_scan_keeps_the_last_successful_measurement(): void
    {
        $good = $this->scan('drain cleaning', 2);
        $good['observed_at'] = '2026-12-20T00:00:00+00:00';
        $failed = $this->scan('drain cleaning', null);
        $failed['observed_at'] = '2026-12-31T00:00:00+00:00';
        $failed['points'] = array_fill(0, 9, ['status' => 'provider_failure', 'position' => null]);

        $merged = app(ObservationMerge::class)->of([
            ['observed_at' => '2026-12-20T00:00:00+00:00', 'ranking' => ['drain cleaning' => $good]],
            ['observed_at' => '2026-12-31T00:00:00+00:00', 'ranking' => ['drain cleaning' => $failed]],
        ]);

        $this->assertSame(9, collect($merged['ranking']['drain cleaning']['points'])->where('status', '!=', 'provider_failure')->count());
        $this->assertSame('2026-12-31T00:00:00+00:00', $merged['ranking']['drain cleaning']['last_attempt'] ?? null);
    }

    public function test_an_all_failed_scan_is_attempted_never_measured(): void
    {
        $observation = $this->observation();
        $observation['discovered'] = [['keyword' => 'drain cleaning', 'volume' => 300, 'confirmed' => true, 'quality' => 'credible']];
        $observation['ranking']['drain cleaning'] = [
            'keyword' => 'drain cleaning',
            'observed_at' => '2026-12-31T16:30:09+00:00',
            'radius_meters' => 5000,
            'grid' => ['rows' => 3, 'columns' => 3],
            'configuration' => ['latitude' => 41.8, 'longitude' => -87.6, 'language' => 'en', 'country' => 'US'],
            'points' => array_fill(0, 9, ['status' => 'provider_failure', 'position' => null]),
            'competitors' => [],
        ];

        $state = app(KeywordLifecycle::class)->state(
            ['keyword' => 'drain cleaning', 'volume' => 300, 'confirmed' => true, 'quality' => 'credible'],
            $observation,
        );

        $this->assertSame(KeywordLifecycle::ATTEMPTED, $state['state']);
    }

    public function test_ranking_freshness_reports_latest_successful_measurement_and_keeps_oldest_active(): void
    {
        $observation = $this->observation();
        $newer = $this->scan('newer search', 2);
        $newer['observed_at'] = '2027-01-01T10:24:42+00:00';
        $older = $this->scan('older search', 3);
        $older['observed_at'] = '2026-12-31T20:20:39+00:00';
        $observation['ranking'] = ['newer search' => $newer, 'older search' => $older];

        $freshness = app(CollectionPlanner::class)->plan($observation)['freshness']['ranking'];

        $this->assertSame('2027-01-01T10:24:42+00:00', $freshness['observed_at']);
        $this->assertSame('2026-12-31T20:20:39+00:00', $freshness['oldest_observed_at']);
    }

    public function test_the_primary_category_is_measured_on_maps_even_without_demand(): void
    {
        $observation = $this->observation();
        $observation['business']['canonical'] = ['primary' => [
            'canonical_id' => 'categories/gcid:dental_clinic',
            'localized_label' => 'Clinică de stomatologie',
            'original_label' => 'Dental clinic',
        ]];
        $observation['discovered'] = [['keyword' => 'clinică de stomatologie', 'volume' => null, 'confirmed' => true, 'quality' => 'credible', 'source' => 'primary_category']];

        $this->assertSame(['clinică de stomatologie'], app(KeywordLifecycle::class)->awaitingMap($observation));
        $this->assertSame('awaiting_map', app(KeywordLifecycle::class)->rows($observation)[0]['state']);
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

        return ['observed_at' => $now, 'demand_at' => $now, 'profile_at' => $now, 'city' => 'Chicago', 'country' => 'United States', 'language' => 'en', 'history' => [], 'unavailable' => [], 'competitors' => [],
            'business' => ['place_id' => 'own', 'host' => null, 'own_names' => [], 'direct_categories' => [], 'categories' => ['Plumber'], 'vertical' => 'home_services'],
            'demand' => [['keyword' => 'emergency plumber', 'volume' => 500, 'group' => 'customer']],
            'ranking' => ['emergency plumber' => $this->scan('emergency plumber', 2)]];
    }
}
