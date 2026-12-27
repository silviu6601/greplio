<?php

namespace Tests\Unit;

use App\Models\ProviderPurchase;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\MeasurementPreflight;
use App\Services\Prospects\ProspectBudgetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class GeographicRankingScanServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ProviderPurchase::query()->delete();
    }

    public function test_scan_samples_a_bounded_grid_and_reports_observed_positions(): void
    {
        $client = Mockery::mock(DataForSeoClient::class);
        $client->shouldReceive('googleMapsLiveAdvancedBatch')
            ->andReturnUsing(function (array $searches): array {
                return array_map(function (array $search): array {
                    $rank = $search['coordinates'] === [46.77, 23.58] ? 1 : 4;

                    return [
                        'items' => [[
                            'items' => [
                                ['title' => 'Demo Dental', 'place_id' => 'demo-place', 'rank_group' => $rank],
                            ],
                        ]],
                        'cost_usd' => 0.002,
                        'raw_status' => 200,
                        'error' => null,
                    ];
                }, $searches);
            });

        $budgets = Mockery::mock(ProspectBudgetService::class);
        $budgets->shouldReceive('reserve')->once()->andReturn(0.01);
        $budgets->shouldReceive('settle')->once();

        $service = new GeographicRankingScanService($client, $budgets, new MeasurementPreflight);
        $result = $service->scan(
            'cabinet stomatologic Iasi',
            'Iasi',
            [46.77, 23.58],
            ['business_name' => 'Demo Dental', 'place_id' => 'demo-place', 'address' => ''],
            'ro',
            1500,
            4,
            1,
            gridColumns: 0,
            gridRows: 0,
        );

        $this->assertCount(5, $result['points']);
        $center = collect($result['points'])->firstWhere(fn (array $point): bool => $point['lat'] === 46.77);
        $this->assertSame(1, $center['position']);
        $this->assertSame('observed', $center['status']);
        $this->assertSame('Bounded DataForSEO Maps coordinate scan; sampled observations, not a universal ranking.', $result['scope']);
    }

    public function test_scan_reports_provider_failures_honestly(): void
    {
        $client = Mockery::mock(DataForSeoClient::class);
        $client->shouldReceive('googleMapsLiveAdvancedBatch')
            ->andReturnUsing(function (array $searches): array {
                return array_map(fn (): array => [
                    'items' => [],
                    'cost_usd' => 0.0,
                    'raw_status' => 0,
                    'error' => 'provider_unavailable',
                ], $searches);
            });

        $budgets = Mockery::mock(ProspectBudgetService::class);
        $budgets->shouldReceive('reserve')->once()->andReturn(0.01);
        $budgets->shouldReceive('settle')->once();

        $service = new GeographicRankingScanService($client, $budgets, new MeasurementPreflight);
        $result = $service->scan(
            'dentist Chicago',
            'Chicago',
            [41.88, -87.62],
            ['business_name' => 'Downtown Dental', 'address' => 'Chicago, IL'],
            'en',
            1000,
            4,
            1,
            gridColumns: 0,
            gridRows: 0,
        );

        $this->assertCount(5, $result['points']);
        $this->assertTrue(collect($result['points'])->every(fn (array $point): bool => $point['status'] === 'provider_failure'));
    }

    public function test_scan_supports_a_rectangular_grid_heatmap(): void
    {
        $client = Mockery::mock(DataForSeoClient::class);
        $client->shouldReceive('googleMapsLiveAdvancedBatch')
            ->andReturnUsing(function (array $searches): array {
                return array_map(fn (): array => [
                    'items' => [[
                        'items' => [
                            ['title' => 'Demo Dental', 'place_id' => 'demo-place', 'rank_group' => 2],
                        ],
                    ]],
                    'cost_usd' => 0.002,
                    'raw_status' => 200,
                    'error' => null,
                ], $searches);
            });

        $budgets = Mockery::mock(ProspectBudgetService::class);
        $budgets->shouldReceive('reserve')->once()->andReturn(0.01);
        $budgets->shouldReceive('settle')->once();

        $service = new GeographicRankingScanService($client, $budgets, new MeasurementPreflight);
        $result = $service->scan(
            'dentist Iasi',
            'Iasi',
            [46.77, 23.58],
            ['business_name' => 'Demo Dental', 'place_id' => 'demo-place', 'address' => ''],
            'ro',
            gridColumns: 7,
            gridRows: 7,
        );

        $this->assertCount(49, $result['points']);
        $this->assertSame(['columns' => 7, 'rows' => 7, 'ring_points_per_ring' => null, 'rings' => null], $result['grid']);
        $lats = collect($result['points'])->pluck('lat');
        $lngs = collect($result['points'])->pluck('lng');
        $this->assertGreaterThan(46.756, $lats->min());
        $this->assertLessThan(46.784, $lats->max());
        $this->assertGreaterThan(23.560, $lngs->min());
        $this->assertLessThan(23.600, $lngs->max());
    }

    public function test_scan_defaults_to_the_canonical_ten_by_ten_grid(): void
    {
        config()->set('services.prospect_intelligence.geo_scan_grid_size', 10);

        $client = Mockery::mock(DataForSeoClient::class);
        $client->shouldReceive('googleMapsLiveAdvancedBatch')
            ->andReturnUsing(function (array $searches): array {
                return array_map(fn (): array => [
                    'items' => [[
                        'items' => [
                            ['title' => 'Demo Dental', 'place_id' => 'demo-place', 'rank_group' => 2],
                        ],
                    ]],
                    'cost_usd' => 0.002,
                    'raw_status' => 200,
                    'error' => null,
                ], $searches);
            });

        $budgets = Mockery::mock(ProspectBudgetService::class);
        $budgets->shouldReceive('reserve')->once()->andReturn(0.01);
        $budgets->shouldReceive('settle')->once();

        $service = new GeographicRankingScanService($client, $budgets, new MeasurementPreflight);
        $result = $service->scan(
            'dentist Iasi',
            'Iasi',
            [46.77, 23.58],
            ['business_name' => 'Demo Dental', 'place_id' => 'demo-place', 'address' => ''],
            'ro',
        );

        $this->assertCount(100, $result['points']);
        $this->assertSame(['columns' => 10, 'rows' => 10, 'ring_points_per_ring' => null, 'rings' => null], $result['grid']);
        $this->assertTrue(collect($result['points'])->every(fn (array $point): bool => isset($point['row'], $point['column'])));
        $this->assertSame(100, collect($result['points'])->unique(fn (array $point): string => $point['row'].':'.$point['column'])->count());
    }

    public function test_scan_aggregates_competitor_area_coverage_without_extra_provider_calls(): void
    {
        $client = Mockery::mock(DataForSeoClient::class);
        $client->shouldReceive('googleMapsLiveAdvancedBatch')
            ->once()
            ->andReturnUsing(fn (array $searches): array => array_map(fn (): array => [
                'items' => [[
                    'items' => [
                        ['title' => 'Rival One', 'place_id' => 'rival-1', 'rank_group' => 1, 'rating' => ['value' => 4.8, 'votes_count' => 120], 'url' => 'https://rival.example', 'domain' => 'rival.example', 'latitude' => 46.77, 'longitude' => 23.58],
                        ['title' => 'Demo Dental', 'place_id' => 'demo-place', 'rank_group' => 2],
                        ['title' => 'Rival Two', 'place_id' => 'rival-2', 'rank_group' => 7],
                        ['title' => 'Far Away', 'place_id' => 'far', 'rank_group' => 15],
                    ],
                ]],
                'cost_usd' => 0.002,
                'raw_status' => 200,
                'error' => null,
            ], $searches));

        $budgets = Mockery::mock(ProspectBudgetService::class);
        $budgets->shouldReceive('reserve')->once()->andReturn(0.01);
        $budgets->shouldReceive('settle')->once();

        $result = (new GeographicRankingScanService($client, $budgets, new MeasurementPreflight))->scan(
            'cabinet stomatologic Iasi',
            'Iasi',
            [46.77, 23.58],
            ['business_name' => 'Demo Dental', 'place_id' => 'demo-place', 'address' => ''],
            'ro',
            1500,
            4,
            1,
            gridColumns: 0,
            gridRows: 0,
        );

        $names = collect($result['competitors'])->pluck('name')->all();
        $this->assertSame(['Rival One', 'Rival Two'], $names);
        $this->assertSame(5, $result['competitors'][0]['top_three_cells']);
        $this->assertSame(0, $result['competitors'][1]['top_three_cells']);
        $this->assertSame(5, $result['competitors'][1]['top_ten_cells']);
        $this->assertSame(4.8, $result['competitors'][0]['rating']);
        $this->assertSame('https://rival.example', $result['competitors'][0]['website']);
        $this->assertSame('rival.example', $result['competitors'][0]['domain']);
        $this->assertSame(46.77, $result['competitors'][0]['latitude']);
        $this->assertSame(23.58, $result['competitors'][0]['longitude']);
        $this->assertNotContains('Demo Dental', $names);
        $this->assertNotContains('Far Away', $names);
    }
}
