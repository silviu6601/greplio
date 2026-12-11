<?php

namespace Tests\Unit;

use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\ProspectBudgetService;
use Mockery;
use Tests\TestCase;

class GeographicRankingScanServiceTest extends TestCase
{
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

        $service = new GeographicRankingScanService($client, $budgets);
        $result = $service->scan(
            'cabinet stomatologic Iasi',
            'Iasi',
            [46.77, 23.58],
            ['business_name' => 'Demo Dental', 'place_id' => 'demo-place', 'address' => ''],
            'ro',
            1500,
            4,
            1,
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

        $service = new GeographicRankingScanService($client, $budgets);
        $result = $service->scan(
            'dentist Chicago',
            'Chicago',
            [41.88, -87.62],
            ['business_name' => 'Downtown Dental'],
            'en',
            1000,
            4,
            1,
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

        $service = new GeographicRankingScanService($client, $budgets);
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
}
