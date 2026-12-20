<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\ProspectReportPresentation;
use Tests\TestCase;

class ProspectReportPresentationTest extends TestCase
{
    public function test_customer_summary_removes_technical_jargon(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'summary' => 'Semantic opportunities and deterministic findings were reviewed for this profile.',
        ]);

        $summary = $service->customerSummary($report);

        $this->assertStringNotContainsString('semantic', strtolower($summary));
        $this->assertStringNotContainsString('deterministic', strtolower($summary));
    }

    public function test_executive_summary_composes_a_structured_growth_assessment(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_name' => 'Acme Dental',
            'business_understanding' => [
                'dimensions' => [
                    'summary' => 'Acme Dental is a dental clinic in Chicago offering general and cosmetic dentistry.',
                    'gaps' => [
                        ['kind' => 'missing', 'detail' => 'The authorized profile has no business description.'],
                    ],
                ],
            ],
            'strengths' => ['Primary category is set.'],
            'opportunities' => [
                [
                    'title' => 'Add a business description',
                    'why_it_matters' => 'A clear description helps customers choose with confidence.',
                    'impact_category' => 'search_relevance',
                    'requires_confirmation' => true,
                ],
            ],
            'limitations' => ['Public data cannot confirm ownership.'],
        ]);

        $summary = $service->executiveSummary($report);

        // The AI business-understanding summary is internal; the lead is composed from verified facts.
        $this->assertStringStartsWith('Acme Dental is listed on Google', $summary['lead']);
        $this->assertStringNotContainsString('offering general and cosmetic dentistry', $summary['lead']);
        $this->assertSame(['Primary category is set.'], $summary['strengths']);
        $this->assertSame('Add a business description', $summary['opportunities'][0]['title']);
        $this->assertContains('The authorized profile has no business description.', $summary['uncertainties']);
        $this->assertNotEmpty($summary['next']);
    }

    public function test_prepared_work_filters_sentiment_selective_review_steps(): void
    {
        $service = app(ProspectReportPresentation::class);

        $sanitized = $service->sanitizedPreparedWork([
            'review_growth_plan' => [
                'steps' => [
                    'Ask satisfied customers for positive reviews.',
                    'Respond to recent reviews with a helpful reply.',
                    'Invite only happy patients to leave reviews.',
                ],
            ],
        ]);

        $this->assertSame(
            ['Respond to recent reviews with a helpful reply.'],
            $sanitized['review_growth_plan']['steps'],
        );
    }

    public function test_competitor_rows_place_subject_first_and_normalize_values(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_name' => 'Acme Coffee',
            'business_snapshot' => ['rating' => 4.5, 'review_count' => 120],
            'competitor_intelligence' => [
                'competitors' => [
                    ['name' => 'Brew Co', 'rating' => 4.9, 'review_count' => 300, 'relationship' => 'direct', 'top_three_cells' => 4, 'top_ten_cells' => 9, 'category' => 'Coffee shop'],
                ],
            ],
        ]);

        $rows = $service->competitorRows($report);

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[0]['is_subject']);
        $this->assertSame('4.5', $rows[0]['rating']);
        $this->assertSame('Brew Co', $rows[1]['name']);
        $this->assertSame(4, $rows[1]['top_three_cells']);
        $this->assertSame(9, $rows[1]['top_ten_cells']);
    }

    public function test_competitor_rows_subject_uses_sampled_keyword_rankings(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_name' => 'Acme Coffee',
            'business_snapshot' => ['rating' => 4.5, 'review_count' => 120],
            'search_visibility' => [
                'geographic' => [
                    [
                        'keyword' => 'coffee near me',
                        'observed_at' => '2026-12-20T17:01:00+00:00',
                        'configuration' => ['grid_rows' => 10, 'grid_columns' => 10, 'fingerprint' => 'fp-coffee-near'],
                        'points' => [
                            ['status' => 'observed', 'position' => 2],
                            ['status' => 'observed', 'position' => 5],
                            ['status' => 'observed', 'position' => null],
                            ['status' => 'provider_failure', 'position' => null],
                        ],
                    ],
                    [
                        'keyword' => 'best coffee chicago',
                        'observed_at' => '2026-12-20T17:02:00+00:00',
                        'configuration' => ['grid_rows' => 10, 'grid_columns' => 10, 'fingerprint' => 'fp-best-coffee'],
                        'points' => [
                            ['status' => 'observed', 'position' => 1],
                            ['status' => 'observed', 'position' => 12],
                        ],
                    ],
                ],
            ],
            'competitor_intelligence' => [
                'competitors' => [
                    ['name' => 'Brew Co', 'relationship' => 'direct', 'relevance' => 'direct', 'top_three_cells' => 1, 'top_ten_cells' => 3, 'category' => 'Coffee shop'],
                ],
            ],
        ]);

        $rows = $service->competitorRows($report);

        $this->assertSame(2, $rows[0]['top_three_cells']);
        $this->assertSame(3, $rows[0]['top_ten_cells']);
        $this->assertSame(1, $rows[1]['top_three_cells']);
        $this->assertSame(3, $rows[1]['top_ten_cells']);
    }

    public function test_prepared_work_filters_romanian_sentiment_selective_review_steps(): void
    {
        $service = app(ProspectReportPresentation::class);

        $sanitized = $service->sanitizedPreparedWork([
            'review_growth_plan' => [
                'steps' => [
                    'Rugați clienții mulțumiți să menționeze serviciul primit și experiența cu NeoQRcode.',
                    'Creați și distribuiți un link direct de recenzie către clienții existenți.',
                ],
            ],
        ]);

        $this->assertSame(
            ['Creați și distribuiți un link direct de recenzie către clienții existenți.'],
            $sanitized['review_growth_plan']['steps'],
        );
    }

    public function test_prepared_work_hides_internal_limitation_description(): void
    {
        $service = app(ProspectReportPresentation::class);

        $sanitized = $service->sanitizedPreparedWork([
            'description' => [
                'text' => 'Detaliile despre ofertă nu sunt furnizate în datele validate.',
                'status' => 'needs_confirmation',
            ],
        ]);

        $this->assertNull($sanitized['description']['text']);
        $this->assertSame('needs_confirmation', $sanitized['description']['status']);
    }

    public function test_profile_findings_separate_confirmed_and_candidate_offerings(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_snapshot' => [],
            'service_inventory' => [
                'primary_category' => 'Plumber',
                'services' => [
                    ['name' => 'Drain cleaning', 'status' => 'existing_appropriate', 'evidence' => ['authorized_profile.service_items']],
                    ['name' => 'Water heater installation', 'status' => 'possible_confirmation', 'evidence' => ['website.services']],
                ],
            ],
        ]);

        $findings = $service->profileFindings($report);

        $this->assertSame('Drain cleaning', $findings['service_inventory']['confirmed'][0]['name']);
        $this->assertSame('Water heater installation', $findings['service_inventory']['candidates'][0]['name']);
    }

    public function test_opening_hours_are_formatted_as_compact_days(): void
    {
        $service = app(ProspectReportPresentation::class);

        $hours = $service->openingHours([
            'work_hours' => [
                'monday' => [['open' => ['hour' => 8, 'minute' => 0], 'close' => ['hour' => 17, 'minute' => 0]]],
                'saturday' => null,
            ],
        ]);

        $this->assertStringContainsString('Monday: 08:00–17:00', $hours);
        $this->assertStringNotContainsString('Saturday: closed', $hours);
    }

    public function test_opening_hours_support_google_business_profile_periods(): void
    {
        $service = app(ProspectReportPresentation::class);

        $hours = $service->openingHours([
            'work_hours' => [
                'periods' => [
                    ['openDay' => 'MONDAY', 'closeDay' => 'MONDAY', 'openTime' => ['hours' => 9], 'closeTime' => ['hours' => 17]],
                    ['openDay' => 'SUNDAY', 'closeDay' => 'SUNDAY', 'openTime' => ['hours' => 9], 'closeTime' => ['hours' => 17]],
                ],
            ],
        ]);

        $this->assertStringContainsString('Monday: 09:00–17:00', $hours);
        $this->assertStringContainsString('Tuesday: closed', $hours);
        $this->assertStringContainsString('Sunday: 09:00–17:00', $hours);
    }

    public function test_keyword_highlights_use_distinct_ai_explanations_instead_of_generic_scope_copy(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_name' => 'Acme Dental',
            'category' => 'Dental clinic',
            'address' => '123 Main Street, Chicago, IL 60601',
            'business_snapshot' => [
                'business_name' => 'Acme Dental',
                'category' => 'Dental clinic',
                'address' => '123 Main Street, Chicago, IL 60601',
            ],
            'search_demand' => [
                'acquisition_keywords' => [
                    [
                        'keyword' => 'dentist Chicago',
                        'intent' => 'navigational',
                        'why_it_matters' => 'People comparing dental clinics across Chicago before booking an appointment.',
                    ],
                    [
                        'keyword' => 'emergency dentist Chicago',
                        'intent' => 'informational',
                        'why_it_matters' => 'People in pain who need an appointment today in Chicago.',
                    ],
                ],
                'candidate_services' => [],
            ],
        ]);

        $highlights = $service->keywordHighlights($report)['acquisition'];

        $this->assertSame('People comparing dental clinics across Chicago before booking an appointment.', $highlights[0]['meaning']);
        $this->assertSame('People in pain who need an appointment today in Chicago.', $highlights[1]['meaning']);
        $this->assertSame('Local discovery', $highlights[0]['intent']);
        $this->assertSame('Service search', $highlights[1]['intent']);
    }

    public function test_candidate_keyword_meaning_keeps_the_unverified_caveat(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_name' => 'Acme Dental',
            'category' => 'Dental clinic',
            'address' => '123 Main Street, Chicago, IL 60601',
            'business_snapshot' => [
                'business_name' => 'Acme Dental',
                'category' => 'Dental clinic',
                'address' => '123 Main Street, Chicago, IL 60601',
            ],
            'search_demand' => [
                'acquisition_keywords' => [],
                'candidate_services' => [
                    [
                        'keyword' => 'cosmetic dentistry Chicago',
                        'intent' => 'commercial',
                        'why_it_matters' => 'People exploring smile and appearance treatments.',
                    ],
                ],
            ],
        ]);

        $candidate = $service->keywordHighlights($report)['candidate_services'][0];

        $this->assertStringContainsString('People exploring smile and appearance treatments.', $candidate['meaning']);
        $this->assertStringContainsString('I only use this if you confirm that you offer it.', $candidate['meaning']);
        $this->assertSame('Unverified opportunity', $candidate['intent']);
    }

    public function test_thirty_second_summary_is_plain_english_and_appropriately_sized(): void
    {
        $service = app(ProspectReportPresentation::class);
        $report = new ProspectReport([
            'business_name' => 'Acme Dental',
            'business_understanding' => [
                'dimensions' => [
                    'summary' => 'Acme Dental is a dental clinic in Chicago.',
                    'gaps' => [],
                ],
            ],
            'strengths' => ['Primary category is set on your Google profile.'],
            'opportunities' => [
                [
                    'title' => 'Add a business description',
                    'why_it_matters' => 'A clear description helps customers choose with confidence.',
                    'impact_category' => 'search_relevance',
                    'requires_confirmation' => true,
                ],
            ],
            'limitations' => [],
        ]);

        $summary = $service->thirtySecondSummary($report);
        $words = str_word_count($summary);

        $this->assertGreaterThanOrEqual(60, $words);
        $this->assertLessThanOrEqual(110, $words);
        $this->assertStringNotContainsString('deterministic', strtolower($summary));
        $this->assertStringNotContainsString('semantic', strtolower($summary));
        $this->assertStringNotContainsString('provider capability', strtolower($summary));
    }

    public function test_ai_manager_catalogue_has_all_features_and_honest_statuses(): void
    {
        $service = app(ProspectReportPresentation::class);
        $features = $service->aiManagerFeatures();

        $this->assertCount(22, $features);
        $this->assertSame(99, $service->aiManagerPricePerLocation());

        foreach ($features as $feature) {
            $this->assertContains($feature['status'], ['live', 'partial', 'coming_soon']);
            $this->assertArrayHasKey('id', $feature);
            $this->assertArrayHasKey('title', $feature);
            $this->assertArrayHasKey('what', $feature);
            $this->assertArrayHasKey('why', $feature);
        }

        $this->assertStringContainsString('keep its recommendations up to date', $service->aiManagerTrustStatement());
    }

    public function test_profile_guard_is_not_marked_available_until_fully_verified(): void
    {
        $service = app(ProspectReportPresentation::class);
        $profileGuard = collect($service->aiManagerFeatures())
            ->firstWhere('id', 'profile_guard');

        $this->assertNotNull($profileGuard);
        $this->assertNotSame('live', $profileGuard['status']);
    }

    public function test_calculator_defaults_follow_the_business_type_and_market_currency(): void
    {
        $service = app(ProspectReportPresentation::class);
        $bar = new ProspectReport(['category' => 'Bar', 'address' => 'Strada Exemplu 1, Iași, Romania']);
        $dentist = new ProspectReport(['category' => 'Dentist', 'address' => '1 Main St, Chicago, IL']);
        $unknown = new ProspectReport(['category' => 'Consultant', 'address' => '1 Main St, Chicago, IL']);

        $this->assertSame('Average spend per visit', $service->calculatorProfile($bar)['basis']);
        $this->assertSame(80.0, $service->calculatorProfile($bar)['customer_value']);
        $this->assertSame('Average revenue per new patient', $service->calculatorProfile($dentist)['basis']);
        $this->assertSame(1200.0, $service->calculatorProfile($dentist)['customer_value']);
        $this->assertSame('Average revenue per new customer', $service->calculatorProfile($unknown)['basis']);
    }
}
