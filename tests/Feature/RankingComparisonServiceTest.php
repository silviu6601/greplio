<?php

namespace Tests\Feature;

use App\Services\Prospects\RankingComparisonService;

class RankingComparisonServiceTest extends FeatureTest
{
    public function test_comparable_scans_produce_explicit_movement(): void
    {
        $baseline = $this->scan('2026-12-19T19:05:28+00:00', [1, 10]);
        $followUp = $this->scan('2026-12-20T13:11:35+00:00', [2, 8]);

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertTrue($result['comparable']);
        $this->assertSame([], $result['incompatibility_reasons']);
        $this->assertSame(2, $result['baseline']['valid_observations']);
        $this->assertSame(1, $result['baseline']['top_three_observations']);
        $this->assertSame(2, $result['follow_up']['top_ten_observations']);
        $this->assertSame(-0.5, $result['movement']['average_rank_delta']);
    }

    public function test_mismatched_configurations_are_not_compared(): void
    {
        $baseline = $this->scan('2026-12-19T19:05:28+00:00', [1, 10], 'fp-a');
        $followUp = $this->scan('2026-12-20T13:11:35+00:00', [2, 8], 'fp-b');

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertFalse($result['comparable']);
        $this->assertNotSame([], $result['incompatibility_reasons']);
        $this->assertNull($result['movement']);
    }

    /**
     * @param  array<int, int>  $positions
     * @return array<string, mixed>
     */
    private function scan(string $observedAt, array $positions, string $fingerprint = 'fp-a'): array
    {
        $points = [];

        foreach ($positions as $index => $position) {
            $points[] = [
                'lat' => 30.3195 + ($index * 0.001),
                'lng' => -97.7108 + ($index * 0.001),
                'query' => 'hvac contractor near me',
                'status' => 'observed',
                'position' => $position,
            ];
        }

        return [
            'observed_at' => $observedAt,
            'points' => $points,
            'configuration' => [
                'fingerprint' => $fingerprint,
                'keyword' => 'hvac contractor near me',
                'country' => 'US',
                'language' => 'en',
                'latitude' => 30.3195,
                'longitude' => -97.7108,
                'radius_meters' => 5000,
                'depth' => 20,
                'grid_columns' => 7,
                'grid_rows' => 7,
            ],
        ];
    }
}
