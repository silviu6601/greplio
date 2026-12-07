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
        $client->shouldReceive('googleMapsLiveAdvanced')
            ->andReturnUsing(function (string $keyword, string $locationName, string $language, int $depth, ?array $coordinates): array {
                $rank = $coordinates === [46.77, 23.58] ? 1 : 4;

                return [
                    'items' => [[
                        'items' => [
                            ['title' => 'Demo Dental', 'place_id' => 'demo-place', 'rank_group' => $rank],
                        ],
                    ]],
                    'cost_usd' => 0.002,
                ];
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
        $client->shouldReceive('googleMapsLiveAdvanced')
            ->andThrow(new \RuntimeException('provider unavailable'));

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
}
