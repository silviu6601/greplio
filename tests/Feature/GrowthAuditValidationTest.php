<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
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
}
