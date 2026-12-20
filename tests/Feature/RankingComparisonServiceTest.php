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
        $this->assertSame(2, $result['movement']['changed_cells']);
        $this->assertCount(2, $result['movement']['cell_changes']);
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

    public function test_historical_coordinate_rounding_reconciles_every_matching_cell(): void
    {
        [$baseline, $followUp] = $this->historicalScans();

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertTrue($result['comparable']);
        $this->assertSame(49, $result['movement']['matched_cells']);
        $this->assertSame(28, $result['movement']['changed_cells']);
        $this->assertSame([], $result['movement']['unmatched_baseline_cells']);
        $this->assertSame([], $result['movement']['unmatched_follow_up_cells']);
        $this->assertSame([], $result['movement']['duplicate_baseline_cells']);
        $this->assertSame([], $result['movement']['duplicate_follow_up_cells']);
        $this->assertCount(28, $result['movement']['cell_changes']);
    }

    public function test_missing_fingerprints_are_not_compared(): void
    {
        $baseline = $this->scan('2026-12-19T19:05:28+00:00', [1, 10]);
        $followUp = $this->scan('2026-12-20T13:11:35+00:00', [2, 8]);
        data_set($baseline, 'configuration.fingerprint', '');
        data_set($followUp, 'configuration.fingerprint', '');

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertFalse($result['comparable']);
        $this->assertStringContainsString('fingerprint', implode(' ', $result['incompatibility_reasons']));
    }

    public function test_reversed_chronology_is_not_compared(): void
    {
        $baseline = $this->scan('2026-12-20T13:11:35+00:00', [1, 10]);
        $followUp = $this->scan('2026-12-19T19:05:28+00:00', [2, 8]);

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertFalse($result['comparable']);
        $this->assertStringContainsString('chronology', implode(' ', $result['incompatibility_reasons']));
    }

    public function test_invalid_timestamp_is_not_compared(): void
    {
        $baseline = $this->scan('not-a-timestamp', [1, 10]);
        $followUp = $this->scan('2026-12-20T13:11:35+00:00', [2, 8]);

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertFalse($result['comparable']);
        $this->assertStringContainsString('timestamp', implode(' ', $result['incompatibility_reasons']));
    }

    public function test_duplicate_cell_identity_is_not_compared(): void
    {
        $baseline = $this->scan('2026-12-19T19:05:28+00:00', [1, 10]);
        $baseline['points'][] = $baseline['points'][0];
        $followUp = $this->scan('2026-12-20T13:11:35+00:00', [2, 8]);

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertFalse($result['comparable']);
        $this->assertStringContainsString('repeats grid cell identities', implode(' ', $result['incompatibility_reasons']));
    }

    public function test_incomplete_grid_is_not_compared(): void
    {
        $baseline = $this->gridScan('2026-12-19T19:05:28+00:00', [[0, 0], [0, 1]]);
        $followUp = $this->gridScan('2026-12-20T13:11:35+00:00', [[0, 0]]);

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertFalse($result['comparable']);
        $this->assertStringContainsString('same grid cells', implode(' ', $result['incompatibility_reasons']));
    }

    public function test_provider_failure_is_never_counted_as_ranking_movement(): void
    {
        $baseline = $this->gridScan('2026-12-19T19:05:28+00:00', [[0, 0], [0, 1]]);
        $followUp = $this->gridScan('2026-12-20T13:11:35+00:00', [[0, 0], [0, 1]], [[0, 0]]);

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertTrue($result['comparable']);
        $this->assertSame(0, $result['movement']['changed_cells']);
        $this->assertSame(1, $result['movement']['unavailable_cells']);
    }

    public function test_explicit_grid_identity_is_used_when_available(): void
    {
        $baseline = [
            'observed_at' => '2026-12-19T19:05:28+00:00',
            'configuration' => ['fingerprint' => 'fp-grid'],
            'points' => [
                ['row' => 0, 'column' => 0, 'lat' => 30.364421, 'lng' => -97.762899, 'status' => 'observed', 'position' => 9],
                ['row' => 0, 'column' => 1, 'lat' => 30.364421, 'lng' => -97.745555, 'status' => 'observed', 'position' => 11],
            ],
        ];
        $followUp = [
            'observed_at' => '2026-12-20T13:11:35+00:00',
            'configuration' => ['fingerprint' => 'fp-grid'],
            'points' => [
                ['row' => 0, 'column' => 0, 'lat' => 30.364422, 'lng' => -97.762899, 'status' => 'observed', 'position' => 2],
                ['row' => 0, 'column' => 1, 'lat' => 30.364421, 'lng' => -97.745555, 'status' => 'observed', 'position' => 11],
            ],
        ];

        $result = app(RankingComparisonService::class)->compare($baseline, $followUp);

        $this->assertSame(2, $result['movement']['matched_cells']);
        $this->assertSame(1, $result['movement']['changed_cells']);
        $this->assertSame('r0-c0', $result['movement']['cell_changes'][0]['cell']);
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
            ],
        ];
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $cells
     * @param  array<int, array{0: int, 1: int}>  $failedCells
     * @return array<string, mixed>
     */
    private function gridScan(string $observedAt, array $cells, array $failedCells = []): array
    {
        $points = [];

        foreach ($cells as $index => [$row, $column]) {
            $failed = in_array([$row, $column], $failedCells, true);
            $points[] = [
                'row' => $row,
                'column' => $column,
                'lat' => 30.364421 + ($row * 0.0086),
                'lng' => -97.762899 + ($column * 0.0173),
                'status' => $failed ? 'provider_failure' : 'observed',
                'position' => $failed ? null : ($index % 9) + 1,
            ];
        }

        return [
            'observed_at' => $observedAt,
            'points' => $points,
            'configuration' => [
                'fingerprint' => 'fp-grid-2x2',
                'grid_columns' => 2,
                'grid_rows' => 1,
            ],
        ];
    }

    /**
     * Reproduces the retained Radiant 7x7 evidence: 49 ordered grid points,
     * 21 of which persisted with a 0.000001 latitude rounding difference
     * between the two scans, and 28 corresponding rank changes.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function historicalScans(): array
    {
        $baselinePoints = [];
        $followUpPoints = [];
        $changed = 0;
        $index = 0;

        for ($row = 0; $row < 7; $row++) {
            for ($column = 0; $column < 7; $column++) {
                $lat = round(30.364421 + ($row * 0.0086), 6);
                $lng = round(-97.762899 + ($column * 0.0173), 6);
                $baselinePosition = ($index % 9) + 1;
                $followUpPosition = $index < 28 ? min(20, $baselinePosition + 1) : $baselinePosition;

                if ($baselinePosition !== $followUpPosition) {
                    $changed++;
                }

                $baselinePoints[] = ['lat' => $lat, 'lng' => $lng, 'status' => 'observed', 'position' => $baselinePosition];
                // The retained follow-up carried a sub-metre rounding drift on 21 rows.
                $driftedLat = $index < 21 ? round($lat + 0.000001, 6) : $lat;
                $followUpPoints[] = ['lat' => $driftedLat, 'lng' => $lng, 'status' => 'observed', 'position' => $followUpPosition];
                $index++;
            }
        }

        $this->assertSame(49, count($baselinePoints));
        $this->assertSame(28, $changed, 'The fixture itself must model the retained 28-rank-change observation.');

        return [
            [
                'observed_at' => '2026-12-19T19:05:28+00:00',
                'points' => $baselinePoints,
                'configuration' => ['fingerprint' => 'fp-historical', 'grid_columns' => 7, 'grid_rows' => 7],
            ],
            [
                'observed_at' => '2026-12-20T13:11:35+00:00',
                'points' => $followUpPoints,
                'configuration' => ['fingerprint' => 'fp-historical', 'grid_columns' => 7, 'grid_rows' => 7],
            ],
        ];
    }
}
