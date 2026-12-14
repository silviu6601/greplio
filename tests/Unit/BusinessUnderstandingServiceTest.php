<?php

namespace Tests\Unit;

use App\Services\Prospects\BusinessUnderstandingService;
use Tests\TestCase;

class BusinessUnderstandingServiceTest extends TestCase
{
    public function test_deterministic_fallback_includes_the_shared_dimensions(): void
    {
        $service = app(BusinessUnderstandingService::class);
        $result = $service->deterministic([
            'business_name' => 'Example Bar',
            'category' => 'Bar',
            'address' => '1 Main St, Iasi',
            'services' => ['Cocktails', 'Live music'],
            'description' => 'A neighbourhood bar.',
        ], 'public', [['kind' => 'missing', 'detail' => 'No opening hours supplied.']]);

        $this->assertSame('deterministic_fallback', $result['mode']);
        $dimensions = $result['dimensions'];

        foreach (['business_identity', 'services_products', 'category', 'target_customers', 'business_model', 'how_customers_choose', 'customer_information_needs', 'geographic_market', 'language_country', 'differentiators', 'gaps', 'summary'] as $key) {
            $this->assertArrayHasKey($key, $dimensions);
        }

        $this->assertSame('confirmed_fact', $dimensions['business_identity']['status']);
        $this->assertSame('observed_evidence', $dimensions['category']['status']);
        $this->assertSame('unknown', $dimensions['how_customers_choose']['status']);
        $this->assertSame('unknown', $dimensions['customer_information_needs']['status']);
        $this->assertSame(['Cocktails', 'Live music'], $dimensions['services_products']['value']);
        $this->assertSame([['kind' => 'missing', 'detail' => 'No opening hours supplied.']], $dimensions['gaps']);
        $this->assertTrue($service->validated($dimensions));
    }

    public function test_validation_rejects_a_missing_dimension_or_invalid_status(): void
    {
        $service = app(BusinessUnderstandingService::class);
        $base = $service->deterministic(['business_name' => 'Example'], 'public')['dimensions'];

        $missing = $base;
        unset($missing['how_customers_choose']);
        $this->assertFalse($service->validated($missing));

        $invalid = $base;
        $invalid['customer_information_needs']['status'] = 'guess';
        $this->assertFalse($service->validated($invalid));
    }

    public function test_enrichment_reuses_review_search_competitor_and_visibility_evidence(): void
    {
        $service = app(BusinessUnderstandingService::class);
        $enrichment = $service->enrichment(
            [
                'reviews_activity' => [
                    'themes' => [
                        'themes' => [
                            ['theme' => 'friendly staff', 'sentiment' => 'positive', 'latest_date' => '2026-07-16', 'excerpt_english' => 'The staff were friendly.'],
                            ['theme' => 'uncleared tables', 'sentiment' => 'complaint', 'latest_date' => '2024-02-01', 'excerpt_english' => 'Tables were not cleared.'],
                        ],
                    ],
                ],
            ],
            [
                'business' => ['rating' => 3.8, 'review_count' => 41],
                'competitors' => [
                    ['name' => 'Other Bar', 'category' => 'Bar', 'rating' => 4.5, 'review_count' => 1073, 'selection_reason' => 'same city', 'distance_meters' => 100],
                ],
                'scope' => 'Compared with one business.',
            ],
            ['scope' => 'Sampled only', 'geographic' => [['keyword' => 'bar iasi', 'points' => [['position' => 3, 'status' => 'observed']]]]],
            [
                'acquisition_keywords' => [['keyword' => 'bar iasi']],
                'candidate_services' => [['keyword' => 'jazz bar']],
            ],
        );

        $this->assertSame('friendly staff', $enrichment['review_themes'][0]['theme']);
        $this->assertSame(['bar iasi'], $enrichment['customer_search_terms']['searches_customers_use']);
        $this->assertSame('jazz bar', $enrichment['customer_search_terms']['offering_candidates'][0]['candidate']);
        $this->assertTrue($enrichment['customer_search_terms']['offering_candidates'][0]['requires_confirmation']);
        $this->assertArrayNotHasKey('distance_meters', $enrichment['competitor_comparison']['competitors'][0]);
        $this->assertSame(3, $enrichment['visibility']['measured'][0]['best_position'] ?? null);
    }

    public function test_input_excludes_observed_at_for_version_reuse(): void
    {
        $service = app(BusinessUnderstandingService::class);
        $input = $service->input(
            ['business_name' => 'Example', 'category' => 'Bar', 'observed_at' => now()->toIso8601String()],
            ['pages' => []],
            ['review_themes' => []],
        );

        $this->assertArrayNotHasKey('observed_at', $input[0]);
    }

    public function test_review_theme_enrichment_excludes_stale_observations(): void
    {
        $service = app(BusinessUnderstandingService::class);
        $enrichment = $service->enrichment([
            'reviews_activity' => ['themes' => ['themes' => [
                ['theme' => 'current praise', 'sentiment' => 'positive', 'latest_date' => now()->subMonths(2)->toDateString()],
                ['theme' => 'old beer price', 'sentiment' => 'positive', 'latest_date' => now()->subYears(5)->toDateString()],
            ]]],
        ], null, null, null);

        $this->assertSame(['current praise'], array_column($enrichment['review_themes'], 'theme'));
    }

    public function test_output_normalization_keeps_customer_decision_readings_as_hypotheses(): void
    {
        $service = app(BusinessUnderstandingService::class);
        $method = new \ReflectionMethod($service, 'normalize');
        $method->setAccessible(true);

        $output = $method->invoke($service, [
            'services_products' => [
                'status' => 'observed_evidence',
                'value' => ['Cocktails', 'Review topics mention live music'],
                'note' => 'From listing.',
            ],
            'how_customers_choose' => ['status' => 'observed_evidence', 'value' => 'People choose for atmosphere.'],
            'customer_information_needs' => ['status' => 'observed_evidence', 'value' => ['Opening hours']],
        ]);

        $this->assertSame('hypothesis', $output['services_products']['status']);
        $this->assertStringContainsString('not confirmed', $output['services_products']['note']);
        $this->assertSame('hypothesis', $output['how_customers_choose']['status']);
        $this->assertSame('hypothesis', $output['customer_information_needs']['status']);
    }
}
