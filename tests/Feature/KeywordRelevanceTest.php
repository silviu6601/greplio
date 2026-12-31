<?php

namespace Tests\Feature;

use App\Services\ContinuousIntelligence\KeywordRelevanceService;
use Tests\TestCase;

class KeywordRelevanceTest extends TestCase
{
    private function observation(string $category = 'Dental clinic', string $language = 'ro', array $extra = []): array
    {
        return [
            'language' => $language,
            'city' => 'Iași',
            'business' => ['name' => 'Dental Clinic Demo', 'categories' => [$category]],
            'listed_services' => [],
            'owner' => ['offered_services' => [], 'declined_services' => []],
            'demand' => [],
            'ranking' => [],
            'discovered' => [],
            'rejected' => [],
            'baseline_keywords' => [],
            ...$extra,
        ];
    }

    public function test_hosting_terms_are_irrelevant_to_a_dental_clinic(): void
    {
        $relevance = app(KeywordRelevanceService::class);
        $observation = $this->observation();

        $this->assertFalse($relevance->relevant('hosting space', $observation, 'ai'));
        $this->assertFalse($relevance->relevant('manage hosting', $observation, 'website'));
        $this->assertTrue($relevance->relevant('radiografie dentara', $observation));
        $this->assertTrue($relevance->relevant('dentist near me', $observation));
    }

    public function test_hosting_terms_stay_relevant_to_a_hosting_company(): void
    {
        $relevance = app(KeywordRelevanceService::class);
        $observation = $this->observation('Web hosting', 'en');

        $this->assertTrue($relevance->relevant('hosting space', $observation, 'ai'));
        $this->assertTrue($relevance->relevant('cpanel hosting', $observation));
    }

    public function test_provider_suggested_service_terms_are_kept_as_unconfirmed_ideas(): void
    {
        $relevance = app(KeywordRelevanceService::class);
        $observation = $this->observation();

        $this->assertTrue($relevance->relevant('braces', $observation, 'keywords_for_keywords'));
        $this->assertFalse($relevance->relevant('braces', $observation, 'ai'));
    }

    public function test_prune_removes_unrelated_observations_but_keeps_report_baseline(): void
    {
        $relevance = app(KeywordRelevanceService::class);
        $observation = $this->observation(extra: [
            'baseline_keywords' => ['albirea dintilor', 'detartraj pret'],
            'demand' => [
                ['keyword' => 'albirea dintilor', 'group' => 'confirm', 'volume' => 20],
                ['keyword' => 'hosting space', 'group' => 'confirm', 'volume' => 10],
                ['keyword' => 'manage hosting', 'group' => 'confirm', 'volume' => 10],
            ],
            'ranking' => [
                'albirea dintilor' => ['points' => []],
                'hosting space' => ['points' => []],
            ],
        ]);

        $pruned = $relevance->prune($observation);

        $this->assertSame(['albirea dintilor'], array_column($pruned['demand'], 'keyword'));
        $this->assertArrayNotHasKey('hosting space', $pruned['ranking']);
        $this->assertArrayHasKey('albirea dintilor', $pruned['ranking']);
        $this->assertContains('hosting space', $pruned['rejected']);
        $this->assertContains('manage hosting', $pruned['rejected']);
    }

    public function test_business_type_terms_are_not_service_questions(): void
    {
        $relevance = app(KeywordRelevanceService::class);
        $observation = $this->observation();

        $this->assertTrue($relevance->isBusinessTypeTerm('clinica dentara', $observation));
        $this->assertTrue($relevance->isBusinessTypeTerm('dentist', $observation));
        $this->assertFalse($relevance->isBusinessTypeTerm('radiografie dentara', $observation));
        $this->assertFalse($relevance->isBusinessTypeTerm('urgente stomatologice', $observation));
    }
}
