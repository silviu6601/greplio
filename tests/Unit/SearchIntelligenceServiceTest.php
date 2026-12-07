<?php

namespace Tests\Unit;

use App\Services\Prospects\SearchIntelligenceService;
use Tests\TestCase;

class SearchIntelligenceServiceTest extends TestCase
{
    public function test_romanian_dental_queries_use_the_local_language_and_locality_not_a_street(): void
    {
        $service = app(SearchIntelligenceService::class);
        $context = $service->resolveContext('RO', 'ro', 'Iasi', 'Neculau nr 2, Iasi, Romania');

        $this->assertSame('Romania', $context['country']);
        $this->assertSame('ro', $context['language']);
        $this->assertSame('Iasi', $context['locality']);

        $queries = $service->localizedQueries(
            ['category' => 'Dental clinic', 'services' => []],
            'Iasi',
            'Romania',
            'ro',
        );

        $this->assertSame([
            'cabinet stomatologic Iasi',
            'cel mai bun cabinet stomatologic Iasi',
            'cabinet stomatologic aproape de Iasi',
        ], $queries);
    }

    public function test_english_queries_are_unchanged_for_a_us_business(): void
    {
        $service = app(SearchIntelligenceService::class);
        $context = $service->resolveContext('US', 'en', 'Chicago', '100 Main St, Chicago, IL 60601');

        $this->assertSame('en', $context['language']);

        $queries = $service->localizedQueries(
            ['category' => 'Dentist', 'services' => []],
            'Chicago',
            'United States',
            'en',
        );

        $this->assertSame([
            'Dentist in Chicago',
            'best Dentist in Chicago',
            'Dentist near Chicago',
        ], $queries);
    }

    public function test_attribute_terms_never_become_ranking_keywords(): void
    {
        $service = app(SearchIntelligenceService::class);
        $queries = $service->localizedQueries(
            ['category' => 'Dental clinic', 'services' => ['Wi-Fi', 'Dental implants']],
            'Iasi',
            'Romania',
            'ro',
        );

        $this->assertNotContains('Wi-Fi in Iasi', $queries);
        $this->assertNotEmpty($queries);
        $this->assertStringStartsWith('cabinet stomatologic', $queries[0]);
    }

    public function test_adaptive_discovery_uses_the_deterministic_fallback_when_ai_brain_is_disabled(): void
    {
        config()->set('services.ai_brain.enabled', false);
        $service = app(SearchIntelligenceService::class);

        $result = $service->discoverQueries(
            ['category' => 'Dentist', 'services' => []],
            'Chicago',
            'United States',
            'en',
        );

        $this->assertSame('fallback', $result['intelligence']['mode']);
        $this->assertContains($result['intelligence']['reason'], ['ai_brain_disabled', 'prompt_unavailable']);
        $this->assertSame([
            'Dentist in Chicago',
            'best Dentist in Chicago',
            'Dentist near Chicago',
        ], $result['queries']);
    }
}
