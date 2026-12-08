<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\ProfileReadinessScore;
use Tests\TestCase;

class ProfileReadinessScoreTest extends TestCase
{
    private function report(array $snapshot, array $visibility = []): ProspectReport
    {
        $snapshot = array_replace([
            'address' => '100 Main St, Chicago, IL 60601',
            'phone' => '3125550100',
            'website' => 'https://example.com',
            'total_photos' => 5,
            'rating' => 4.7,
            'review_count' => 40,
        ], $snapshot);

        return new ProspectReport([
            'audit_mode' => 'public',
            'business_snapshot' => $snapshot,
            'search_visibility' => [
                'queries' => $visibility ?: [['query' => 'Dentist in Chicago', 'position' => 3, 'status' => 'observed']],
            ],
            'competitor_comparison' => ['review_count' => ['competitor_median' => 40]],
        ]);
    }

    public function test_description_quality_maps_to_distinct_levels_not_just_length(): void
    {
        $service = app(ProfileReadinessScore::class);

        $strong = $service->compute($this->report([
            'business_name' => 'Northside Dental',
            'category' => 'Dentist',
            'description' => 'Family dentist in Chicago offering preventive care, fillings and emergency appointments for patients of all ages.',
        ]));
        $weak = $service->compute($this->report([
            'business_name' => 'Northside Dental',
            'category' => 'Dentist',
            'description' => 'The best dental office. Come to us. We are the best and we are great.',
        ]));

        $this->assertSame(100.0, data_get($strong, 'components.2.score'));
        $this->assertLessThan(100, data_get($weak, 'components.2.score'));
    }

    public function test_unknown_fields_are_neutral_and_photos_are_not_scored_by_count(): void
    {
        $service = app(ProfileReadinessScore::class);

        $result = $service->compute($this->report([
            'business_name' => 'Cafe',
            'category' => 'Coffee shop',
            'total_photos' => 40,
        ], [['query' => 'Coffee shop in Chicago', 'position' => 5, 'status' => 'observed']]));

        $visual = collect($result['components'])->firstWhere('key', 'visuals');
        $this->assertNotNull($visual['score']);
        $this->assertLessThan(100, $visual['score']);
        $this->assertStringContainsString('not assumed', $visual['explanation']);
    }

    public function test_insufficient_evidence_is_reported_honestly(): void
    {
        $service = app(ProfileReadinessScore::class);

        $report = new ProspectReport([
            'audit_mode' => 'public',
            'business_snapshot' => ['business_name' => 'Sparse'],
            'search_visibility' => ['queries' => []],
            'competitor_comparison' => [],
        ]);
        $result = $service->compute($report);

        $this->assertNull($result['score']);
        $this->assertTrue($result['insufficient_evidence']);
    }

    public function test_local_visibility_is_not_part_of_profile_optimization(): void
    {
        $service = app(ProfileReadinessScore::class);

        $result = $service->compute($this->report([
            'business_name' => 'Northside Dental',
            'category' => 'Dentist',
            'description' => 'Family dentist in Chicago offering preventive care and fillings.',
        ]));

        $this->assertSame(4, $result['methodology_version']);
        $this->assertNull(collect($result['components'])->firstWhere('key', 'visibility'));
        $this->assertArrayNotHasKey('visibility_score', $result);
    }
}
