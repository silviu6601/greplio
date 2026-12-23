<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\LocalVisibilityService;
use Tests\TestCase;

class LocalVisibilityServiceTest extends TestCase
{
    public function test_visibility_percent_excludes_provider_failures_from_denominator(): void
    {
        $result = (new LocalVisibilityService)->compute([
            'geographic' => [[
                'points' => [
                    ['query' => 'dentist loop chicago', 'position' => 1, 'status' => 'observed'],
                    ['query' => 'dentist loop chicago', 'position' => 2, 'status' => 'observed'],
                    ['query' => 'dentist loop chicago', 'position' => null, 'status' => 'provider_failure'],
                    ['query' => 'dentist loop chicago', 'position' => null, 'status' => 'not_observed_within_sampled_depth'],
                ],
            ]],
        ]);

        $this->assertSame(3, $result['valid_observations']);
        $this->assertSame(1, $result['provider_failures']);
        $this->assertSame(2, $result['top_three_observations']);
        $this->assertSame(1, $result['not_found_within_sampled_depth']);
        $this->assertSame(67, $result['score']);
    }

    public function test_not_found_observation_counts_as_below_top_three(): void
    {
        $result = (new LocalVisibilityService)->compute([
            'heatmap' => [
                'points' => [
                    ['query' => 'coffee near me', 'position' => 4, 'status' => 'observed'],
                    ['query' => 'coffee near me', 'position' => null, 'status' => 'not_observed_within_sampled_depth'],
                ],
            ],
        ]);

        $this->assertSame(2, $result['valid_observations']);
        $this->assertSame(0, $result['top_three_observations']);
        $this->assertSame(0, $result['score']);
        $this->assertNotNull($result['average_total_rank_penalized']);
    }

    public function test_no_valid_observations_returns_null_score(): void
    {
        $result = (new LocalVisibilityService)->compute([
            'queries' => [
                ['query' => 'dentist near me', 'position' => null, 'status' => 'provider_failure'],
            ],
        ]);

        $this->assertSame(0, $result['valid_observations']);
        $this->assertNull($result['score']);
        $this->assertFalse($result['sufficient_evidence']);
    }

    public function test_penalized_total_uses_search_depth_plus_one_for_not_found(): void
    {
        $result = (new LocalVisibilityService)->compute([
            'search_depth' => 20,
            'queries' => [
                ['query' => 'plumber chicago', 'position' => 2, 'status' => 'observed'],
                ['query' => 'plumber chicago', 'position' => null, 'status' => 'not_observed_within_sampled_depth'],
            ],
        ]);

        $this->assertSame(11.5, $result['average_total_rank_penalized']);
    }

    public function test_scan_profile_adapts_to_service_area_businesses(): void
    {
        $service = new LocalVisibilityService;

        $storefront = $service->scanProfile(['category' => 'Coffee shop']);
        $serviceArea = $service->scanProfile(['category' => 'Heating contractor', 'business_model' => 'Service-area business']);
        $plumber = $service->scanProfile(['category' => 'Plumber']);

        $this->assertSame(1000, $storefront['radius_meters']);
        $this->assertSame(5000, $serviceArea['radius_meters']);
        $this->assertSame(5000, $plumber['radius_meters']);
        $this->assertSame(10, $storefront['grid_columns']);
        $this->assertSame(10, $storefront['grid_rows']);
        $this->assertSame(10, $serviceArea['grid_columns']);
        $this->assertSame(10, $serviceArea['grid_rows']);
        $this->assertSame(10, $plumber['grid_columns']);
        $this->assertSame(10, $plumber['grid_rows']);
        $this->assertSame('google_maps', $serviceArea['surface']);
    }

    public function test_per_keyword_rankings_separate_measurement_and_failure(): void
    {
        $result = (new LocalVisibilityService)->perKeywordRankings([
            'geographic' => [[
                'keyword' => 'dentist near me',
                'points' => [
                    ['position' => 1, 'status' => 'observed'],
                    ['position' => 4, 'status' => 'observed'],
                    ['position' => null, 'status' => 'observed'],
                    ['position' => null, 'status' => 'provider_failure'],
                ],
                'configuration' => ['fingerprint' => 'abc'],
            ]],
        ]);

        $this->assertCount(1, $result);
        $this->assertSame('dentist near me', $result[0]['keyword']);
        $this->assertSame(3, $result[0]['valid_points']);
        $this->assertSame(1, $result[0]['provider_failures']);
        $this->assertSame(2, $result[0]['found']);
        $this->assertSame(1, $result[0]['top_three']);
        $this->assertSame(2, $result[0]['top_ten']);
        $this->assertSame(1, $result[0]['best_position']);
        $this->assertSame('abc', $result[0]['configuration']['fingerprint']);
    }

    public function test_offering_ranking_never_treats_keyword_fragments_as_verified_offerings(): void
    {
        $report = new ProspectReport([
            'search_visibility' => [
                'geographic' => [[
                    'keyword' => 'pediatric dentist near me',
                    'points' => [
                        ['position' => 3, 'status' => 'observed'],
                    ],
                ]],
            ],
            'search_demand' => [
                'service_keyword_intelligence' => [
                    'by_keyword' => [
                        'pediatric dentist near me' => [
                            'offering' => 'pediatric near',
                            'relation' => 'candidate_offering',
                            'service_key' => 'pediatric-near',
                        ],
                    ],
                ],
            ],
            'service_inventory' => [
                'confirmed_offerings' => [],
                'candidate_offerings' => [
                    ['id' => 'pediatric-near', 'name' => 'pediatric near', 'status' => 'possible_confirmation'],
                ],
            ],
        ]);

        $result = (new LocalVisibilityService)->offeringRanking($report);

        $this->assertSame([], $result['offerings']);
        $this->assertSame('pediatric near', $result['candidate_offerings'][0]['offering']);
        $this->assertSame('unconfirmed', $result['candidate_offerings'][0]['measurement']);
    }

    public function test_offering_ranking_distinguishes_measured_not_measured_and_unmeasured_verified_offerings(): void
    {
        $report = new ProspectReport([
            'search_visibility' => [
                'geographic' => [[
                    'keyword' => 'water heater repair Chicago',
                    'points' => [
                        ['position' => 2, 'status' => 'observed'],
                        ['position' => 8, 'status' => 'observed'],
                    ],
                ]],
            ],
            'search_demand' => [
                'service_keyword_intelligence' => [
                    'by_keyword' => [
                        'water heater repair Chicago' => [
                            'offering' => 'Water Heater Repair',
                            'relation' => 'confirmed_offering',
                            'service_key' => 'water-heater-repair',
                        ],
                    ],
                ],
            ],
            'service_inventory' => [
                'confirmed_offerings' => [
                    ['id' => 'water-heater-repair', 'name' => 'Water Heater Repair', 'status' => 'not_evaluated'],
                    ['id' => 'sewer-repair', 'name' => 'Sewer Repair', 'status' => 'not_evaluated'],
                ],
                'candidate_offerings' => [],
            ],
        ]);

        $result = (new LocalVisibilityService)->offeringRanking($report);
        $measured = collect($result['offerings'])->firstWhere('offering_id', 'water-heater-repair');
        $unmeasured = collect($result['offerings'])->firstWhere('offering_id', 'sewer-repair');

        $this->assertSame('measured', $measured['measurement']);
        $this->assertSame(2, $measured['valid_points']);
        $this->assertSame('lacking_keyword_evidence', $unmeasured['measurement']);
        $this->assertNull($unmeasured['valid_points']);
    }

    public function test_geographic_patterns_identify_stronger_visibility_with_distance(): void
    {
        $result = (new LocalVisibilityService)->geographicPatterns([
            'geographic' => [[
                'keyword' => 'plumber Chicago',
                'request' => ['centre' => ['lat' => 41.88, 'lng' => -87.63]],
                'points' => [
                    ['lat' => 41.88, 'lng' => -87.63, 'position' => null, 'status' => 'observed'],
                    ['lat' => 41.879, 'lng' => -87.629, 'position' => null, 'status' => 'observed'],
                    ['lat' => 41.878, 'lng' => -87.628, 'position' => null, 'status' => 'observed'],
                    ['lat' => 41.877, 'lng' => -87.627, 'position' => 1, 'status' => 'observed'],
                    ['lat' => 41.876, 'lng' => -87.626, 'position' => 2, 'status' => 'observed'],
                    ['lat' => 41.875, 'lng' => -87.625, 'position' => 3, 'status' => 'observed'],
                    ['lat' => 41.874, 'lng' => -87.624, 'position' => 1, 'status' => 'observed'],
                ],
            ]],
        ]);

        $this->assertSame('stronger_with_distance', $result[0]['pattern']);
        $this->assertGreaterThan(0, $result[0]['found_share_gap_pp']);
    }
}
