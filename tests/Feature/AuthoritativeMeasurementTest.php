<?php

namespace Tests\Feature;

use App\Services\Prospects\LocalVisibilityService;

class AuthoritativeMeasurementTest extends FeatureTest
{
    public function test_repeated_measurements_are_not_summed_into_the_headline(): void
    {
        $service = app(LocalVisibilityService::class);
        $visibility = [
            'search_depth' => 20,
            'geographic' => [
                $this->scan('hvac contractor near me', '2026-12-19T00:00:00+00:00', 7, 21),
                $this->scan('hvac repair', '2026-12-19T01:00:00+00:00', 7, 27),
                $this->scan('hvac maintenance', '2026-12-19T02:00:00+00:00', 7, 2),
                $this->scan('hvac contractor near me', '2026-12-20T17:01:54+00:00', 10, 52),
                $this->scan('hvac contractor near me', '2026-12-20T17:04:53+00:00', 10, 51),
            ],
        ];

        $authoritative = $service->authoritativeScans($visibility);
        $headline = $service->computeForScans(array_values(array_filter(
            $authoritative['current'],
            fn (array $scan): bool => $service->gridSize($scan) === 100,
        )));

        $this->assertSame(51, $headline['top_three_observations']);
        $this->assertSame(100, $headline['valid_observations']);
        $this->assertCount(3, $authoritative['current']);
        $this->assertCount(1, $authoritative['historical']);
        $this->assertCount(1, $authoritative['prior']);
    }

    public function test_single_grid_measurements_remain_aggregated(): void
    {
        $service = app(LocalVisibilityService::class);
        $visibility = [
            'search_depth' => 20,
            'geographic' => [
                $this->scan('hvac repair', '2026-12-20T00:00:00+00:00', 10, 40),
                $this->scan('drain cleaning', '2026-12-20T01:00:00+00:00', 10, 35),
            ],
        ];

        $current = $service->computeForScans($service->authoritativeScans($visibility)['current']);

        $this->assertSame(200, $current['valid_observations']);
        $this->assertSame(75, $current['top_three_observations']);
    }

    /**
     * @return array<string, mixed>
     */
    private function scan(string $keyword, string $observedAt, int $grid, int $topThree): array
    {
        $points = [];
        $total = $grid * $grid;

        for ($i = 0; $i < $total; $i++) {
            $row = intdiv($i, $grid);
            $column = $i % $grid;
            $position = $i < $topThree ? 1 : 8;
            $points[] = [
                'cell' => "r{$row}-c{$column}",
                'lat' => 30.0 + $row * 0.001,
                'lng' => -97.0 + $column * 0.001,
                'position' => $position,
                'status' => 'observed',
            ];
        }

        return [
            'keyword' => $keyword,
            'observed_at' => $observedAt,
            'configuration' => [
                'grid_rows' => $grid,
                'grid_columns' => $grid,
                'depth' => 20,
                'fingerprint' => 'fp-'.$keyword.'-'.$grid,
            ],
            'points' => $points,
        ];
    }
}
