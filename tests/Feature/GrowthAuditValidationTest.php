<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\Prospects\CompetitorIntelligenceService;
use App\Services\Prospects\GrowthActionPlanner;
use App\Services\Prospects\KeywordIntelligenceService;
use App\Services\Prospects\MeasurementPreflight;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\QueryTaxonomy;
use App\Services\Prospects\ReviewReplyDraftService;
use App\Services\Prospects\ReviewThemeService;
use App\Services\Prospects\SearchIntelligenceService;
use App\Services\Prospects\TrackingPortfolio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class GrowthAuditValidationTest extends TestCase
{
    public function test_romanian_and_us_markets_resolve_from_structured_evidence(): void
    {
        $search = app(SearchIntelligenceService::class);
        $romania = $search->resolveContext(null, 'en', 'Iași', 'Bloc SD1, Iași', 47.1669, 27.5465);
        $us = $search->resolveContext('US', null, 'Austin', '100 Congress Ave', 30.2672, -97.7431);

        $this->assertSame(['Romania', 'ro'], [$romania['country'], $romania['language']]);
        $this->assertSame(['United States', 'en'], [$us['country'], $us['language']]);
    }

    public function test_preflight_refuses_a_wrong_market_before_any_purchase(): void
    {
        $business = ['place_id' => 'abc', 'country_code' => 'RO'];

        $this->expectException(ProspectIntelligenceException::class);

        app(MeasurementPreflight::class)->assert($business, 'Romania', 'en', 'bar iași', [47.1669, 27.5465], 1500, 49, 20);
    }

    public function test_a_place_name_is_never_a_service(): void
    {
        $taxonomy = app(QueryTaxonomy::class);
        $business = ['category' => 'Bar', 'address' => 'Bulevardul Dacia, Iași'];

        $this->assertFalse($taxonomy->namesAnOffering('bar dacia iași', $business, 'Iași'));
        $this->assertFalse($taxonomy->namesAnOffering('bar near me', $business, 'Iași'));
        $this->assertTrue($taxonomy->namesAnOffering('cocktail bar iași', $business, 'Iași'));
    }

    public function test_measured_searches_stay_frozen(): void
    {
        $demand = app(TrackingPortfolio::class)->freeze(
            ['geo_tracking_candidates' => [['keyword' => 'bar iași']]],
            ['geographic' => [['keyword' => 'baruri în Iași']]],
        );

        $this->assertSame(['baruri în Iași'], array_column($demand['geo_tracking_candidates'], 'keyword'));
        $this->assertSame(['bar iași'], array_column($demand['future_tracking_candidates'], 'keyword'));
    }

    public function test_an_identical_paid_request_is_bought_once_and_a_failure_can_be_retried(): void
    {
        config()->set('services.prospect_intelligence.keyword_cache_enabled', true);
        Cache::flush();
        $once = new ReflectionMethod(KeywordIntelligenceService::class, 'once');
        $service = app(KeywordIntelligenceService::class);
        $purchases = 0;
        $buy = function () use (&$purchases): array {
            $purchases++;

            return ['items' => [], 'cost_usd' => 0.02];
        };
        $request = fn (string $seed, string $language) => $once->invoke($service, 'keyword_suggestions', [$seed, 'Romania', $language, 30], $buy);

        $this->assertSame(0.02, $request('bar iasi', 'ro')['cost_usd']);
        $this->assertSame(0.0, $request('bar iasi', 'ro')['cost_usd']);
        $this->assertSame(1, $purchases);
        $request('bar iasi', 'en');
        $this->assertSame(2, $purchases);

        try {
            $once->invoke($service, 'search_volume', ['x'], fn (): array => throw new RuntimeException('down'));
            $this->fail('The failure must surface.');
        } catch (RuntimeException) {
        }

        $once->invoke($service, 'search_volume', ['x'], $buy);
        $this->assertSame(3, $purchases);
    }

    public function test_old_and_safety_related_complaints_are_not_presented_as_current_advice(): void
    {
        $result = app(ReviewThemeService::class)->judge([
            'themes' => [
                ['theme' => 'Limited beer selection', 'sentiment' => 'complaint', 'mentions' => 1, 'latest_date' => '2022-10-01'],
                ['theme' => 'Refused more drinks', 'sentiment' => 'complaint', 'mentions' => 1, 'latest_date' => '2024-07-01', 'excerpt_english' => 'They refused to serve us'],
                ['theme' => 'Rude staff', 'sentiment' => 'complaint', 'mentions' => 2, 'latest_date' => '2024-07-01'],
                ['theme' => 'Friendly staff', 'sentiment' => 'praise', 'mentions' => 2, 'latest_date' => '2026-07-16'],
            ],
            'recommendations' => [
                ['theme' => 'Limited beer selection', 'action' => 'Add more beers.'],
                ['theme' => 'Refused more drinks', 'action' => 'Serve customers who ask.'],
                ['theme' => 'Rude staff', 'action' => 'Train the staff.'],
            ],
        ], Carbon::parse('2026-12-13'));
        $actions = implode(' ', array_column($result['recommendations'], 'action'));

        $this->assertStringNotContainsString('Add more beers', $actions);
        $this->assertStringNotContainsString('Serve customers', $actions);
        // The audit cannot know the business has such a rule, so it must not tell the owner to keep one.
        $this->assertStringContainsString('cannot show whether declining service was right', $actions);
        $this->assertStringContainsString('Check whether this still happens', $actions);
        $this->assertStringContainsString('Customers differ', (string) $result['themes'][2]['note']);
    }

    public function test_reply_drafts_reject_admissions_and_promises(): void
    {
        $reviews = ['r1' => ['rating' => 1, 'text' => 'Cold food'], 'r2' => ['rating' => 5, 'text' => 'Great place']];
        $items = app(ReviewReplyDraftService::class)->verified(['replies' => [
            ['review_id' => 'r1', 'reply' => 'It was our fault, here is a refund.', 'reply_english' => 'It was our fault, here is a refund.'],
            ['review_id' => 'r2', 'reply' => 'Thank you for visiting.', 'reply_english' => 'Thank you for visiting.'],
            ['review_id' => 'r9', 'reply' => 'Unknown review.', 'reply_english' => 'Unknown review.'],
        ]], $reviews);

        $this->assertSame(['r2'], array_column($items, 'review_id'));
    }

    public function test_the_plan_accepts_only_eligible_actions_in_dependency_order(): void
    {
        $planner = app(GrowthActionPlanner::class);
        $actions = $planner->inventory(['category' => 'Bar'], [], []);
        $rows = [];

        foreach (array_keys($actions) as $index => $ref) {
            $rows[] = ['ref' => $ref, 'week' => min(4, $index + 1), 'why' => 'It helps customers decide.'];
        }

        $this->assertNotNull($planner->validated(['actions' => $rows], $actions));
        $this->assertNull($planner->validated(['actions' => [...$rows, ['ref' => 'invented', 'week' => 1, 'why' => 'x']]], $actions));

        $reordered = array_map(fn (array $row): array => [...$row, 'week' => $row['ref'] === 'offerings' ? 4 : ($row['ref'] === 'description' ? 1 : $row['week'])], $rows);
        $this->assertNull($planner->validated(['actions' => $reordered], $actions));
    }

    public function test_every_tied_leader_is_listed_and_the_business_is_compared(): void
    {
        $competitor = fn (string $name, int $three, int $ten): array => ['name' => $name, 'place_id' => $name, 'top_three_cells' => $three, 'top_ten_cells' => $ten];
        $report = new ProspectReport(['business_name' => 'Target', 'search_visibility' => ['geographic' => [[
            'points' => [['status' => 'observed', 'position' => 2], ['status' => 'observed', 'position' => 12]],
            'competitors' => [$competitor('A', 2, 2), $competitor('B', 1, 1), $competitor('C', 0, 2)],
        ]]]]);
        $presentation = app(ProspectReportPresentation::class);

        $this->assertSame(['A', 'C'], array_column($presentation->areaLeaders($report, 1), 'name'));
        $this->assertSame([50, 50], [$presentation->areaTarget($report)['top_three_share'], $presentation->areaTarget($report)['top_ten_share']]);
    }

    public function test_competitor_intelligence_does_not_assert_relevance_from_category_alone(): void
    {
        $business = ['business_name' => 'Target Dental', 'category' => 'Dentist', 'place_id' => 'target'];
        $discovered = app(CompetitorIntelligenceService::class)->discover(
            $business,
            ['competitors' => []],
            ['geographic' => [[
                'keyword' => 'dentist chicago',
                'competitors' => [
                    ['name' => 'Same Dentist', 'place_id' => 'p1', 'category' => 'Dentist', 'top_three_cells' => 4, 'top_ten_cells' => 8],
                    ['name' => 'Cosmetic Studio', 'place_id' => 'p2', 'category' => 'Cosmetic dentist', 'top_three_cells' => 2, 'top_ten_cells' => 4],
                    ['name' => 'Coffee Roasters', 'place_id' => 'p3', 'category' => 'Coffee shop', 'top_three_cells' => 1, 'top_ten_cells' => 2],
                ],
            ]]],
        );

        $this->assertSame([], $discovered['direct']);
        $this->assertSame([], $discovered['service_specific']);
        $this->assertSame(
            ['Same Dentist', 'Cosmetic Studio', 'Coffee Roasters'],
            array_column($discovered['search_result'], 'name'),
        );
        $this->assertSame(
            ['independent', 'independent', 'independent'],
            array_column($discovered['search_result'], 'ownership'),
        );
    }

    public function test_service_gaps_use_only_confirmed_offerings(): void
    {
        $business = ['business_name' => 'Target Dental', 'category' => 'Dentist', 'place_id' => 'target'];
        $report = new ProspectReport([
            'business_name' => 'Target Dental',
            'category' => 'Dentist',
            'business_snapshot' => $business,
            'service_inventory' => [
                'confirmed_offerings' => [
                    ['id' => 'dental-cleaning', 'name' => 'Dental cleaning', 'status' => 'not_evaluated'],
                ],
                'candidate_offerings' => [
                    ['id' => 'pediatric-dentistry', 'name' => 'Pediatric dentistry', 'status' => 'possible_confirmation'],
                ],
            ],
            'search_demand' => [
                'service_keyword_intelligence' => [
                    'by_keyword' => [
                        ['keyword' => 'dental cleaning chicago', 'relation' => 'confirmed_offering', 'service_key' => 'dental-cleaning'],
                        ['keyword' => 'pediatric dentist chicago', 'relation' => 'candidate', 'service_key' => 'pediatric-dentistry'],
                    ],
                ],
            ],
            'search_visibility' => [
                'geographic' => [[
                    'keyword' => 'dental cleaning chicago',
                    'points' => array_fill(0, 20, ['status' => 'observed', 'position' => 9]),
                    'competitors' => [
                        ['name' => 'Smile Studio', 'place_id' => 'p1', 'category' => 'Dentist', 'top_three_cells' => 12, 'top_ten_cells' => 18],
                    ],
                ]],
            ],
        ]);

        $gaps = app(CompetitorIntelligenceService::class)->serviceGaps(
            $report,
            $business,
            ['direct' => [['name' => 'Smile Studio', 'place_id' => 'p1', 'relationship' => 'direct']], 'service_specific' => [], 'search_result' => []],
            $report->search_visibility,
            $report->search_demand,
        );

        $this->assertNotEmpty($gaps);
        $this->assertSame(['dental-cleaning'], array_unique(array_column($gaps, 'offering_id')));
        $this->assertStringContainsString('Smile Studio', $gaps[0]['reading']);
    }

    public function test_reconcile_downgrades_offering_specific_without_a_confirmed_offering(): void
    {
        $intelligence = [
            'summary' => 'old summary',
            'direct' => [],
            'service_specific' => [
                [
                    'name' => 'Coffee Shop',
                    'place_id' => 'coffee',
                    'ownership' => 'independent',
                    'relevance' => 'offering_specific',
                    'relevance_reason' => 'Competes for coffee-shop searches.',
                    'relevance_confidence' => 0.7,
                    'abstained' => false,
                ],
            ],
            'search_result' => [],
            'branches' => [],
            'internal' => [],
            'co_located' => [],
            'competitors' => [],
            'gaps' => [],
            'keyword_comparisons' => [],
            'profile_comparisons' => [],
        ];

        $reconciled = app(CompetitorIntelligenceService::class)->reconcileIntelligence(
            $intelligence,
            ['Dental cleaning'],
            'Target Dental',
        );

        $this->assertSame([], $reconciled['service_specific']);
        $this->assertSame('Coffee Shop', $reconciled['search_result'][0]['name']);
        $this->assertSame('search_only', $reconciled['search_result'][0]['relevance']);
        $this->assertStringContainsString('did not surface a competitor', $reconciled['summary']);
    }

    public function test_reconcile_downgrades_a_contradicted_indirect_competitor(): void
    {
        $intelligence = [
            'summary' => 'old summary',
            'direct' => [],
            'service_specific' => [
                [
                    'name' => 'Lobby Cafe',
                    'place_id' => 'lobby',
                    'ownership' => 'independent',
                    'relevance' => 'indirect',
                    'relevance_reason' => 'Broad lunch alternative but no cafeteria offering confirmed.',
                    'relevance_confidence' => 0.5,
                    'abstained' => false,
                ],
            ],
            'search_result' => [],
            'branches' => [],
            'internal' => [],
            'co_located' => [],
            'competitors' => [],
            'gaps' => [],
            'keyword_comparisons' => [],
            'profile_comparisons' => [],
        ];

        $reconciled = app(CompetitorIntelligenceService::class)->reconcileIntelligence(
            $intelligence,
            [],
            'Manny Cafeteria',
        );

        $this->assertSame([], $reconciled['service_specific']);
        $this->assertSame('Lobby Cafe', $reconciled['search_result'][0]['name']);
        $this->assertTrue($reconciled['search_result'][0]['abstained']);
    }

    public function test_competitor_identity_uses_stable_cid_and_separates_other_branches(): void
    {
        $business = [
            'business_name' => 'Target Dental',
            'category' => 'Dentist',
            'place_id' => 'target-place',
            'cid' => 'target-cid',
        ];
        $discovered = app(CompetitorIntelligenceService::class)->discover(
            $business,
            ['competitors' => []],
            ['geographic' => [[
                'keyword' => 'dentist chicago',
                'competitors' => [
                    ['name' => 'Smile Studio', 'place_id' => 'old-place', 'cid' => 'smile-cid', 'category' => 'Dentist', 'top_three_cells' => 8, 'top_ten_cells' => 12],
                    ['name' => 'Smile Studio', 'place_id' => 'different-place', 'cid' => 'smile-cid', 'category' => 'Dentist', 'top_three_cells' => 2, 'top_ten_cells' => 4],
                    ['name' => 'Target Dental', 'place_id' => 'branch-place', 'cid' => 'branch-cid', 'category' => 'Dentist', 'top_three_cells' => 3, 'top_ten_cells' => 5],
                ],
            ]]],
        );

        $this->assertSame(['Smile Studio'], array_column($discovered['search_result'], 'name'));
        $this->assertSame(10, $discovered['search_result'][0]['top_three_cells']);
        $this->assertSame(['Target Dental'], array_column($discovered['branches'], 'name'));
    }

    public function test_competitor_identity_merges_name_and_address_observations_without_double_counting(): void
    {
        $business = ['business_name' => 'Target Dental', 'category' => 'Dentist', 'place_id' => 'target'];
        $discovered = app(CompetitorIntelligenceService::class)->discover(
            $business,
            ['competitors' => [
                ['name' => 'Smile Studio', 'address' => '10 N State St', 'category' => 'Dentist', 'rating' => 4.8, 'review_count' => 90],
            ]],
            ['geographic' => [[
                'keyword' => 'dentist chicago',
                'competitors' => [
                    ['name' => 'Smile Studio', 'place_id' => 'smile-place', 'category' => 'Dentist', 'top_three_cells' => 8, 'top_ten_cells' => 12],
                ],
            ]]],
        );

        $this->assertSame(['Smile Studio'], array_column($discovered['search_result'], 'name'));
        $this->assertSame(8, $discovered['search_result'][0]['top_three_cells']);
        $this->assertSame('10 N State St', $discovered['search_result'][0]['address']);
    }

    public function test_internal_listing_is_not_classified_as_a_competitor(): void
    {
        $business = [
            'business_name' => 'Lincoln Park Zoo',
            'category' => 'Zoo',
            'place_id' => 'zoo-place',
            'website' => 'https://www.lpzoo.org/',
        ];
        $discovered = app(CompetitorIntelligenceService::class)->discover(
            $business,
            ['competitors' => []],
            ['geographic' => [[
                'keyword' => 'zoo in chicago',
                'competitors' => [
                    ['name' => 'Pritzker Family Children\'s Zoo', 'place_id' => 'pritzker', 'category' => 'Zoo', 'website' => 'https://www.lpzoo.org/exhibits/pritzker/', 'top_three_cells' => 1, 'top_ten_cells' => 1],
                    ['name' => 'Brookfield Zoo', 'place_id' => 'brookfield', 'category' => 'Zoo', 'website' => 'https://www.brookfieldzoo.org/', 'top_three_cells' => 2, 'top_ten_cells' => 2],
                ],
            ]]],
        );

        $this->assertSame(['Pritzker Family Children\'s Zoo'], array_column($discovered['internal'], 'name'));
        $this->assertSame(['Brookfield Zoo'], array_column($discovered['search_result'], 'name'));
    }

    public function test_same_category_listing_on_a_campus_with_internal_anchor_is_internal(): void
    {
        $business = [
            'business_name' => 'Lincoln Park Zoo',
            'category' => 'Zoo',
            'place_id' => 'zoo-place',
            'website' => 'https://www.lpzoo.org/',
            'location' => ['latitude' => 41.921703, 'longitude' => -87.6336403],
        ];
        $discovered = app(CompetitorIntelligenceService::class)->discover(
            $business,
            ['competitors' => []],
            ['geographic' => [[
                'keyword' => 'zoo in chicago',
                'competitors' => [
                    ['name' => 'Farm in the Zoo', 'place_id' => 'farm', 'category' => 'Zoo', 'website' => 'https://www.lpzoo.org/exhibits/farm-in-the-zoo/', 'latitude' => 41.9172818, 'longitude' => -87.6335739, 'top_three_cells' => 1, 'top_ten_cells' => 1],
                    ['name' => 'Kovler Lion House and Pepper Family Wildlife Center', 'place_id' => 'kovler', 'category' => 'Zoo', 'latitude' => 41.9213432, 'longitude' => -87.6333294, 'top_three_cells' => 0, 'top_ten_cells' => 1],
                    ['name' => 'Brookfield Zoo', 'place_id' => 'brookfield', 'category' => 'Zoo', 'website' => 'https://www.brookfieldzoo.org/', 'latitude' => 41.8337, 'longitude' => -87.8336, 'top_three_cells' => 2, 'top_ten_cells' => 2],
                ],
            ]]],
        );

        $this->assertSame(['Farm in the Zoo', 'Kovler Lion House and Pepper Family Wildlife Center'], array_column($discovered['internal'], 'name'));
        $this->assertSame(['Brookfield Zoo'], array_column($discovered['search_result'], 'name'));
    }

    public function test_same_address_listing_without_ownership_evidence_is_co_located(): void
    {
        $business = [
            'business_name' => 'The Hotel',
            'category' => 'Hotel',
            'place_id' => 'hotel-place',
            'address' => '2001 N Clark St, Chicago, IL 60614',
            'website' => 'https://www.thehotel.com/',
        ];
        $discovered = app(CompetitorIntelligenceService::class)->discover(
            $business,
            ['competitors' => []],
            ['geographic' => [[
                'keyword' => 'hotel chicago',
                'competitors' => [
                    ['name' => 'Hotel Restaurant', 'place_id' => 'restaurant-place', 'address' => '2001 N Clark St, Chicago, IL 60614', 'category' => 'Restaurant', 'top_three_cells' => 0, 'top_ten_cells' => 1],
                ],
            ]]],
        );

        $this->assertSame(['Hotel Restaurant'], array_column($discovered['co_located'], 'name'));
        $this->assertSame([], $discovered['direct']);
    }

    public function test_distinct_competitor_branches_are_kept_separate(): void
    {
        $business = ['business_name' => 'Target Dental', 'category' => 'Dentist', 'place_id' => 'target'];
        $discovered = app(CompetitorIntelligenceService::class)->discover(
            $business,
            ['competitors' => []],
            ['geographic' => [[
                'keyword' => 'dentist chicago',
                'competitors' => [
                    ['name' => 'Smile Studio', 'place_id' => 'smile-north', 'address' => '10 N State St', 'category' => 'Dentist', 'top_three_cells' => 4, 'top_ten_cells' => 6],
                    ['name' => 'Smile Studio', 'place_id' => 'smile-south', 'address' => '20 S State St', 'category' => 'Dentist', 'top_three_cells' => 2, 'top_ten_cells' => 3],
                ],
            ]]],
        );

        $this->assertCount(2, $discovered['search_result']);
        $this->assertSame(['10 N State St', '20 S State St'], array_column($discovered['search_result'], 'address'));
    }

    public function test_competitor_keyword_comparisons_mark_branded_searches_on_identical_grid(): void
    {
        $discovered = [
            'direct' => [['name' => 'Smile Studio', 'place_id' => 'p1', 'cid' => 'c1', 'relationship' => 'direct']],
            'service_specific' => [],
            'search_result' => [],
            'branches' => [],
        ];
        $comparisons = app(CompetitorIntelligenceService::class)->keywordComparisons(
            ['geographic' => [[
                'keyword' => 'target dental chicago',
                'points' => array_fill(0, 20, ['status' => 'observed', 'position' => 5]),
                'competitors' => [['name' => 'Smile Studio', 'place_id' => 'p1', 'cid' => 'c1', 'top_three_cells' => 14]],
            ]]],
            ['own_brand_keywords' => ['target dental chicago']],
            $discovered,
        );

        $this->assertTrue($comparisons[0]['branded']);
        $this->assertSame(20, $comparisons[0]['valid_points']);
        $this->assertSame('Smile Studio', $comparisons[0]['leading_competitors'][0]['name']);
        $this->assertSame(70.0, $comparisons[0]['leading_competitors'][0]['top_three_share']);
    }
}
