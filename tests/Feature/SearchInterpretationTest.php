<?php

namespace Tests\Feature;

use App\Services\ContinuousIntelligence\OpportunityCandidates;
use App\Services\ContinuousIntelligence\SearchDiscovery;
use App\Services\ContinuousIntelligence\SearchInterpretation;
use App\Services\ContinuousIntelligence\SearchQuality;
use App\Services\Prospects\GrowthOpportunityEngine as Engine;
use Tests\TestCase;

class SearchInterpretationTest extends TestCase
{
    private function observation(string $category, string $language, string $city, array $canonical = []): array
    {
        return [
            'language' => $language,
            'city' => $city,
            'business' => [
                'name' => 'Demo',
                'categories' => [$category],
                'canonical' => $canonical,
                'direct_categories' => [$category],
                'rating' => null,
                'reviews' => null,
                'vertical' => null,
                'host' => null,
                'own_names' => [],
                'customers' => 'customers',
                'operating' => [],
            ],
            'listed_services' => [],
            'website_services' => [],
            'owner' => ['offered_services' => [], 'declined_services' => []],
            'confirmed' => [],
            'declined' => [],
            'unavailable' => [],
            'demand' => [],
            'ranking' => [],
            'discovered' => [],
            'rejected' => [],
            'baseline_keywords' => [],
            'observed_at' => '2026-12-31T00:00:00+00:00',
            'demand_at' => null,
            'profile_at' => null,
            'own_hours' => null,
            'posts_observed' => false,
            'own_posts' => 0,
            'recurring_complaints' => 0,
            'priorities' => [],
            'prepared' => ['description' => [], 'posts' => [], 'actions' => []],
        ];
    }

    public function test_romanian_dental_category_variations_are_not_services(): void
    {
        $service = app(SearchInterpretation::class);
        $observation = $this->observation('Clinică de stomatologie', 'ro', 'Iași', [
            'primary' => ['canonical_id' => 'categories/gcid:dental_clinic', 'original_label' => 'Dental clinic', 'localized_label' => 'Clinică de stomatologie'],
        ]);

        foreach ([
            'cabinet stomatologic Iași',
            'cabinet stomatologic Iași Tătărași',
            'cabinet stomatologic Iași Păcurari',
            'cabinet stomatologic Iași prețuri',
            'cabinet stomatologic Iași non stop',
            'cabinet stomatologic Iași CAS',
        ] as $keyword) {
            $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret($keyword, $observation)['concept'], $keyword);
        }
    }

    public function test_romanian_services_keep_one_identity_across_modifiers(): void
    {
        $service = app(SearchInterpretation::class);
        $observation = $this->observation('Clinică de stomatologie', 'ro', 'Iași', [
            'primary' => ['canonical_id' => 'categories/gcid:dental_clinic', 'original_label' => 'Dental clinic', 'localized_label' => 'Clinică de stomatologie'],
        ]);

        $this->assertSame(SearchInterpretation::SERVICE, $service->interpret('implant dentar Iași', $observation)['concept']);
        $this->assertSame('implant dentar', $service->interpret('implant dentar Iași', $observation)['service']);
        $this->assertSame('implant dentar', $service->interpret('prețuri implant dentar', $observation)['service']);
    }

    public function test_geographic_searches_are_not_services_for_a_plumber(): void
    {
        $service = app(SearchInterpretation::class);
        $observation = $this->observation('Plumber', 'en', 'New York');

        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('plumber Brooklyn', $observation)['concept']);
        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('plumber Queens', $observation)['concept']);
        $this->assertSame('water heater installation', $service->interpret('water heater installation', $observation)['service']);
        $this->assertSame(SearchInterpretation::SERVICE, $service->interpret('water heater installation', $observation)['concept']);
        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('24-hour plumber', $observation)['concept']);
    }

    public function test_restaurant_and_hotel_regression_examples(): void
    {
        $service = app(SearchInterpretation::class);

        $restaurant = $this->observation('Restaurant', 'de', 'Berlin');
        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('Restaurant Berlin Mitte', $restaurant)['concept']);
        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('Restaurant mit Terrasse', $restaurant)['concept']);
        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('Italienisches Restaurant', $restaurant)['concept']);

        $hotel = $this->observation('Hotel', 'es', 'Madrid');
        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('hotel cerca del centro', $hotel)['concept']);
        $this->assertSame(SearchInterpretation::BUSINESS_TYPE, $service->interpret('hotel con piscina', $hotel)['concept']);
        $this->assertSame(SearchInterpretation::SERVICE, $service->interpret('desayuno incluido', $hotel)['concept']);
    }

    public function test_geographic_variations_do_not_become_owner_questions(): void
    {
        $observation = $this->observation('Clinică de stomatologie', 'ro', 'Iași', [
            'primary' => ['canonical_id' => 'categories/gcid:dental_clinic', 'original_label' => 'Dental clinic', 'localized_label' => 'Clinică de stomatologie'],
        ]);
        $observation['website_services'] = [];
        $observation['confirmed'] = [];
        $observation['declined'] = [];
        $observation['discovered'] = array_map(fn (string $keyword): array => [
            'keyword' => $keyword, 'confirmed' => false, 'source' => 'autocomplete', 'volume' => null, 'quality' => 'credible',
        ], [
            'cabinet stomatologic iași',
            'cabinet stomatologic iași tătărași',
            'cabinet stomatologic iași prețuri',
            'implant dentar iași',
            'prețuri implant dentar',
        ]);

        $candidates = app(OpportunityCandidates::class)->from($observation);
        $questions = collect($candidates)
            ->where('type', Engine::TYPE_UNCONFIRMED_SERVICE)
            ->pluck('offering')
            ->all();

        $this->assertContains('implant dentar', $questions);
        $this->assertNotContains('cabinet stomatologic iași', $questions);
        $this->assertNotContains('cabinet stomatologic iași tătărași', $questions);
        $this->assertCount(1, array_filter($questions, fn (string $question): bool => str_contains($question, 'implant dentar')));
    }

    public function test_secondary_language_ai_suggestions_stay_uncertain_in_romania(): void
    {
        $observation = $this->observation('Clinică de stomatologie', 'ro', 'Iași', [
            'primary' => ['canonical_id' => 'categories/gcid:dental_clinic', 'original_label' => 'Dental clinic', 'localized_label' => 'Clinică de stomatologie'],
        ]);
        $observation['discovered'] = [
            ['keyword' => 'dental services', 'confirmed' => false, 'source' => 'legacy_ai', 'volume' => null, 'first_seen' => '2026-12-30T00:00:00+00:00'],
            ['keyword' => 'cabinet stomatologic', 'confirmed' => false, 'source' => 'legacy_ai', 'volume' => null, 'first_seen' => '2026-12-30T00:00:00+00:00'],
        ];

        $rows = app(SearchDiscovery::class)->merge($observation, []);
        $byKeyword = collect($rows)->keyBy('keyword');

        $this->assertSame(SearchQuality::UNCERTAIN, $byKeyword['dental services']['quality']);
        $this->assertSame(SearchQuality::CREDIBLE, $byKeyword['cabinet stomatologic']['quality']);
    }

    public function test_branded_and_informational_searches_never_become_owner_questions(): void
    {
        $observation = $this->observation('Clinică de stomatologie', 'ro', 'Iași', [
            'primary' => ['canonical_id' => 'categories/gcid:dental_clinic', 'original_label' => 'Dental clinic', 'localized_label' => 'Clinică de stomatologie'],
        ]);
        $observation['discovered'] = array_map(fn (string $keyword): array => [
            'keyword' => $keyword, 'confirmed' => false, 'source' => 'keywords_for_keywords', 'volume' => 10, 'quality' => 'credible',
        ], [
            'white dental clinic preturi',
            'velvet stomatologie',
            'zeeddent clinic recenzii',
            'vindecare extractie masea de minte',
            'turism dentar',
            'turism stomatologic',
            'zeeddent',
        ]);

        $candidates = app(OpportunityCandidates::class)->from($observation);
        $questions = collect($candidates)->where('type', Engine::TYPE_UNCONFIRMED_SERVICE)->pluck('offering')->all();

        $this->assertNotContains('white dental clinic', $questions);
        $this->assertNotContains('velvet stomatologie', $questions);
        $this->assertNotContains('zeeddent', $questions);
        $this->assertNotContains('vindecare extractie masea de minte', $questions);
        $this->assertNotContains('turism dentar', $questions);
        $this->assertNotContains('turism stomatologic', $questions);
    }

    public function test_equivalent_service_phrases_share_one_question(): void
    {
        $observation = $this->observation('Clinică de stomatologie', 'ro', 'Iași', [
            'primary' => ['canonical_id' => 'categories/gcid:dental_clinic', 'original_label' => 'Dental clinic', 'localized_label' => 'Clinică de stomatologie'],
        ]);
        $observation['discovered'] = [
            ['keyword' => 'implant dentar iași', 'confirmed' => false, 'source' => 'autocomplete', 'volume' => null, 'quality' => 'credible'],
            ['keyword' => 'prețuri implant dentar', 'confirmed' => false, 'source' => 'keywords_for_keywords', 'volume' => null, 'quality' => 'credible'],
        ];

        $candidates = app(OpportunityCandidates::class)->from($observation);
        $questions = collect($candidates)->where('type', Engine::TYPE_UNCONFIRMED_SERVICE)->pluck('offering')->all();

        $this->assertCount(1, array_values(array_filter($questions, fn (string $question): bool => str_contains($question, 'implant dentar'))));
    }

    public function test_related_treatment_wordings_become_one_question_but_imaging_stays_distinct(): void
    {
        $observation = $this->observation('Clinică de stomatologie', 'ro', 'Iași', [
            'primary' => ['canonical_id' => 'categories/gcid:dental_clinic', 'original_label' => 'Dental clinic', 'localized_label' => 'Clinică de stomatologie'],
        ]);
        $observation['discovered'] = array_map(fn (string $keyword): array => [
            'keyword' => $keyword, 'confirmed' => false, 'source' => 'keywords_for_keywords', 'volume' => 10, 'quality' => 'credible',
        ], [
            'tratament canal masea microscop pret',
            'tratament microscop dentar',
            'tratament nerv dinte',
            'tratamentul endodontic',
            'tomograf dentar pret',
        ]);

        $candidates = app(OpportunityCandidates::class)->from($observation);
        $questions = collect($candidates)->where('type', Engine::TYPE_UNCONFIRMED_SERVICE)->pluck('offering')->all();

        $treatments = array_values(array_filter($questions, fn (string $question): bool => str_contains($question, 'tratament')));
        $this->assertCount(1, $treatments, 'Related treatment searches must share one question.');
        $this->assertContains('tomograf dentar', $questions, 'Imaging is a separate offering.');
    }
}
