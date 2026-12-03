<?php

namespace Tests\Unit;

use App\Services\Prospects\ProspectReportService;
use ReflectionMethod;
use Tests\TestCase;

class ProspectOpportunityNormalizationTest extends TestCase
{
    public function test_review_opportunity_is_not_mapped_to_photo_upload_by_median_word(): void
    {
        $normalized = $this->normalize([
            'field' => 'reviews',
            'title' => 'Strengthen genuine review momentum (gap vs selected comparator median)',
            'observed' => 'The business has 2889 public reviews in this snapshot.',
            'evidence_keys' => ['public_observation.review_count', 'deterministic_comparison.review_count'],
            'action_key' => null,
        ]);

        $this->assertSame('reviews', $normalized['field']);
        $this->assertNull($normalized['action_key']);
    }

    public function test_amenity_terms_map_to_attributes_not_services(): void
    {
        $normalized = $this->normalize([
            'field' => 'services',
            'title' => 'Add customer-facing amenities/services (WiFi, patio)',
            'observed' => 'The website mentions free WiFi and patio space.',
            'evidence_keys' => ['public_observation.services', 'website.abc'],
            'action_key' => 'confirm_services',
        ]);

        $this->assertSame('attributes', $normalized['field']);
        $this->assertNull($normalized['action_key']);
    }

    /**
     * @param  array<string, mixed>  $opportunity
     * @return array<string, mixed>
     */
    private function normalize(array $opportunity): array
    {
        $method = new ReflectionMethod(ProspectReportService::class, 'normalizePublicOpportunity');
        $method->setAccessible(true);

        return $method->invoke(app(ProspectReportService::class), $opportunity);
    }
}
