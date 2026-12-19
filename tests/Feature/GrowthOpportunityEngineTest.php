<?php

namespace Tests\Feature;

use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProspectReport;
use App\Models\Tenant;
use App\Services\Prospects\GrowthOpportunityEngine;
use App\Services\Prospects\ProspectReportPresentation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GrowthOpportunityEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_confirmed_service_with_measured_weakness_becomes_a_competitor_gap_opportunity(): void
    {
        $report = $this->plumbingReport();
        $output = app(GrowthOpportunityEngine::class)->generate($report, persist: false);
        $gap = collect($output['opportunities'])->firstWhere('type', GrowthOpportunityEngine::TYPE_COMPETITOR_GAP);

        $this->assertNotNull($gap);
        $this->assertSame('Water Heater Repair', $gap['offering']);
        $this->assertGreaterThan(0, $gap['score']);
        $this->assertSame('high', $gap['priority']);
        $this->assertSame([], $gap['missing_factors']);
        $this->assertSame(90, $gap['confidence']);
    }

    public function test_unmeasured_confirmed_service_is_research_not_confirmation(): void
    {
        $report = $this->plumbingReport();
        $output = app(GrowthOpportunityEngine::class)->generate($report, persist: false);
        $measurement = collect($output['opportunities'])->firstWhere('type', GrowthOpportunityEngine::TYPE_UNMEASURED_OFFERING);

        $this->assertNotNull($measurement);
        $this->assertSame('Toilet Repair', $measurement['offering']);
        $this->assertSame('none', $measurement['owner_involvement']);
        $this->assertNotSame('service_confirmation', $measurement['owner_involvement']);
    }

    public function test_unconfirmed_service_without_demand_is_suppressed(): void
    {
        $report = $this->plumbingReport(candidateDemandVolume: null);
        $output = app(GrowthOpportunityEngine::class)->generate($report, persist: false);

        $this->assertFalse(collect($output['opportunities'])->contains(fn (array $row): bool => $row['type'] === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE));
    }

    public function test_declined_service_is_not_suggested_again(): void
    {
        $report = $this->plumbingReport();
        $engine = app(GrowthOpportunityEngine::class);
        $engine->recordDecision($report, 'service', 'Tankless Water Heater Installation', 'no', teamId: 7);

        $output = $engine->generate($report, null, null, 7, false);
        $unconfirmed = collect($output['opportunities'])->filter(fn (array $row): bool => $row['type'] === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE);

        $this->assertTrue($unconfirmed->every(fn (array $row): bool => $row['offering'] !== 'Tankless Water Heater Installation'));
    }

    public function test_confirmed_service_is_remembered_across_runs(): void
    {
        $report = $this->plumbingReport();
        $engine = app(GrowthOpportunityEngine::class);
        $engine->recordDecision($report, 'service', 'Tankless Water Heater Installation', 'yes_business_hours', 'business_hours', 7);

        $output = $engine->generate($report, null, null, 7, false);
        $confirmed = collect($output['opportunities'])->firstWhere('offering', 'Tankless Water Heater Installation');

        $this->assertNotNull($confirmed);
        $this->assertSame('confirmed', $confirmed['lifecycle_state']);
        $this->assertSame(100, $confirmed['factors']['business_relevance']);
    }

    public function test_ask_later_defers_question_without_repeating_it(): void
    {
        $report = $this->plumbingReport();
        $engine = app(GrowthOpportunityEngine::class);
        $engine->recordDecision($report, 'service', 'Tankless Water Heater Installation', 'ask_later', teamId: 7);

        $output = $engine->generate($report, null, null, 7, false);
        $deferred = collect($output['opportunities'])->firstWhere('offering', 'Tankless Water Heater Installation');

        $this->assertNotNull($deferred);
        $this->assertSame('deferred', $deferred['lifecycle_state']);
        $this->assertFalse(collect($output['questions'])->contains(fn (array $row): bool => $row['offering'] === 'Tankless Water Heater Installation'));
    }

    public function test_decisions_are_scoped_and_isolated(): void
    {
        $report = $this->plumbingReport();
        $engine = app(GrowthOpportunityEngine::class);
        $engine->recordDecision($report, 'service', 'Tankless Water Heater Installation', 'no', teamId: 7);

        $otherScope = $engine->generate($report, null, null, 8, false);
        $unconfirmed = collect($otherScope['opportunities'])->filter(fn (array $row): bool => $row['type'] === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE);

        $this->assertTrue($unconfirmed->contains(fn (array $row): bool => $row['offering'] === 'Tankless Water Heater Installation'));
    }

    public function test_repeated_generation_does_not_duplicate_persisted_opportunities(): void
    {
        $report = $this->plumbingReport();
        $report->save();
        app(GrowthOpportunityEngine::class)->generate($report, null, null, null, true);
        app(GrowthOpportunityEngine::class)->generate($report, null, null, null, true);

        $count = GrowthOpportunity::query()->where('prospect_report_id', $report->getKey())->count();
        $distinct = GrowthOpportunity::query()
            ->where('prospect_report_id', $report->getKey())
            ->distinct()
            ->count(['business_key', 'opportunity_key']);

        $this->assertSame($distinct, $count);
        $this->assertGreaterThan(0, $count);
    }

    public function test_presentation_exposes_growth_opportunities(): void
    {
        $report = $this->plumbingReport();
        $report->save();
        $presentation = app(ProspectReportPresentation::class)->forReport($report);

        $this->assertArrayHasKey('growth_opportunities', $presentation);
        $this->assertArrayHasKey('priorities', $presentation['growth_opportunities']);
    }

    public function test_strength_only_report_has_no_actionable_priority(): void
    {
        $report = $this->plumbingReport();
        $report->competitor_intelligence = [
            'gap_opportunities' => [],
            'unmeasured_offerings' => [],
            'strengths' => [
                ['offering' => 'Water Heater Repair', 'offering_id' => 'water-heater-repair', 'reading' => 'Strong top-three coverage.'],
            ],
        ];

        $output = app(GrowthOpportunityEngine::class)->generate($report, persist: false);

        $this->assertSame([], $output['priorities']);
        $this->assertNotEmpty($output['working']);
        $this->assertSame(GrowthOpportunityEngine::TYPE_STRONG_PERFORMER, $output['working'][0]['type']);
    }

    public function test_unconfirmed_service_is_a_question_not_a_priority(): void
    {
        $report = $this->plumbingReport();
        $report->competitor_intelligence = [
            'gap_opportunities' => [],
            'unmeasured_offerings' => [],
            'strengths' => [],
        ];

        $output = app(GrowthOpportunityEngine::class)->generate($report, persist: false);

        $this->assertTrue(collect($output['priorities'])->every(fn (array $row): bool => $row['type'] !== GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE));
        $this->assertNotEmpty($output['questions']);
        $this->assertSame(GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE, $output['questions'][0]['type']);
    }

    public function test_differently_cased_service_names_collapse_to_one_identity(): void
    {
        $report = $this->plumbingReport();
        $report->service_inventory = [
            'primary_category' => 'Plumber',
            'candidate_offerings' => [
                ['id' => 'whr-a', 'name' => 'Water heater repair', 'status' => 'market_opportunity', 'evidence' => ['search_demand']],
                ['id' => 'whr-b', 'name' => 'Water Heater Repair', 'status' => 'market_opportunity', 'evidence' => ['search_demand']],
            ],
        ];
        $report->search_demand = [
            'acquisition_keywords' => [
                ['keyword' => 'water heater repair Chicago', 'intent' => 'commercial', 'search_volume_local' => 120, 'search_volume_national' => null, 'requires_confirmation' => true],
            ],
            'service_keyword_intelligence' => [
                'by_service' => [],
                'by_keyword' => [
                    'water heater repair Chicago' => ['offering' => 'Water Heater Repair', 'relation' => 'market_opportunity'],
                ],
            ],
        ];

        $output = app(GrowthOpportunityEngine::class)->generate($report, persist: false);
        $unconfirmed = collect($output['opportunities'])->filter(fn (array $row): bool => $row['type'] === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE);

        $this->assertSame(1, $unconfirmed->count());
        $this->assertSame('Water Heater Repair', $unconfirmed->first()['offering']);
    }

    public function test_confirmed_unconfirmed_service_gets_an_actionable_title(): void
    {
        $report = $this->plumbingReport();
        $engine = app(GrowthOpportunityEngine::class);
        $engine->recordDecision($report, 'service', 'Tankless Water Heater Installation', 'yes_business_hours', 'business_hours', 7);

        $output = $engine->generate($report, null, null, 7, false);
        $confirmed = collect($output['opportunities'])->firstWhere('offering', 'Tankless Water Heater Installation');

        $this->assertNotNull($confirmed);
        $this->assertSame('confirmed', $confirmed['lifecycle_state']);
        $this->assertSame('Add Tankless Water Heater Installation', $confirmed['title']);
        $this->assertStringNotContainsString('Check whether', $confirmed['title']);
    }

    public function test_legacy_snapshot_without_recommendation_class_is_reconciled(): void
    {
        $report = $this->plumbingReport();
        $report->competitor_intelligence = [
            'gap_opportunities' => [],
            'unmeasured_offerings' => [],
            'strengths' => [
                ['offering' => 'Water Heater Repair', 'offering_id' => 'water-heater-repair', 'reading' => 'Strong top-three coverage.'],
            ],
        ];
        $legacy = app(GrowthOpportunityEngine::class)->generate($report, persist: false);
        $strength = $legacy['working'][0];
        unset($strength['recommendation_class']);
        $legacy['priorities'] = [$strength];
        $legacy['working'] = [];
        $legacy['conclusion'] = [
            'headline' => 'I found 1 opportunity worth acting on first for Test Plumbing.',
            'top' => ['Keep monitoring Water Heater Repair'],
            'question_count' => 0,
            'working_count' => 0,
        ];
        $report->growth_opportunities = $legacy;
        $report->save();

        $presentation = app(ProspectReportPresentation::class)->forReport($report);

        $this->assertSame([], $presentation['growth_opportunities']['priorities']);
        $this->assertNotEmpty($presentation['growth_opportunities']['working']);
        $this->assertSame([], $presentation['growth_summary']['priorities']);
        $planActions = collect($presentation['growth_plan'])->flatMap(fn (array $week): array => $week['actions'])->all();
        $this->assertContains('connect', array_column($planActions, 'id'));
        $this->assertNotContains($strength['opportunity_key'], array_column($planActions, 'id'));
        $this->assertLessThanOrEqual(4, max(collect($presentation['growth_plan'])->pluck('week')->all()));
    }

    public function test_installation_does_not_borrow_repair_demand(): void
    {
        $report = $this->plumbingReport();
        $report->competitor_intelligence = [
            'gap_opportunities' => [],
            'unmeasured_offerings' => [
                ['offering' => 'Water Heater Installation', 'offering_id' => 'water-heater-installation', 'measurement' => 'lacking_keyword_evidence'],
            ],
            'strengths' => [],
        ];
        $report->search_demand = [
            'acquisition_keywords' => [
                ['keyword' => 'water heater repair Chicago', 'intent' => 'commercial', 'search_volume_local' => 320, 'requires_confirmation' => false],
            ],
            'service_keyword_intelligence' => [
                'by_service' => [
                    ['offering' => 'Water Heater Installation', 'keywords' => ['water heater repair Chicago']],
                ],
                'by_keyword' => [
                    'water heater repair Chicago' => ['offering' => 'Water Heater Repair', 'relation' => 'confirmed_offering'],
                ],
            ],
        ];

        $output = app(GrowthOpportunityEngine::class)->generate($report, persist: false);
        $measurement = collect($output['opportunities'])->firstWhere('offering', 'Water Heater Installation');

        $this->assertNotNull($measurement);
        $this->assertNull($measurement['factors']['local_demand']);
        $this->assertSame([], $measurement['keyword_cluster']['keywords']);
    }

    public function test_persisted_opportunities_are_isolated_per_tenant(): void
    {
        $report = $this->plumbingReport();
        $report->save();
        $first = Tenant::factory()->create();
        $second = Tenant::factory()->create();
        $firstLocation = Location::factory()->create(['tenant_id' => $first->getKey()]);
        $secondLocation = Location::factory()->create(['tenant_id' => $second->getKey()]);

        app(GrowthOpportunityEngine::class)->generate($report, $first->getKey(), $firstLocation->getKey(), null, true);
        app(GrowthOpportunityEngine::class)->generate($report, $second->getKey(), $secondLocation->getKey(), null, true);

        $firstCount = GrowthOpportunity::query()->where('location_id', $firstLocation->getKey())->count();
        $secondCount = GrowthOpportunity::query()->where('location_id', $secondLocation->getKey())->count();

        $this->assertGreaterThan(0, $firstCount);
        $this->assertSame($firstCount, $secondCount);
        $this->assertSame(0, GrowthOpportunity::query()
            ->where('location_id', $firstLocation->getKey())
            ->where('scope_key', 'location:'.$secondLocation->getKey())
            ->count());
    }

    private function plumbingReport(?int $candidateDemandVolume = 90): ProspectReport
    {
        $report = new ProspectReport;
        $report->forceFill([
            'uuid' => (string) Str::uuid(),
            'listing_key' => 'test:'.Str::uuid(),
            'public_token_hash' => hash('sha256', Str::random(32)),
            'expires_at' => Carbon::parse('2026-12-31 12:00:00'),
            'business_name' => 'Test Plumbing',
            'category' => 'Plumber',
            'address' => '123 Main St, Chicago, IL 60601',
            'audit_mode' => 'public',
            'status' => 'completed',
            'analysis_status' => 'completed_with_ai',
            'observed_at' => Carbon::parse('2026-12-18 12:00:00'),
            'created_at' => Carbon::parse('2026-12-18 12:00:00'),
            'business_snapshot' => [
                'business_name' => 'Test Plumbing',
                'category' => 'Plumber',
                'address' => '123 Main St, Chicago, IL 60601',
            ],
            'service_inventory' => [
                'primary_category' => 'Plumber',
                'existing_preserved' => ['Water Heater Repair', 'Toilet Repair'],
                'confirmed_offerings' => [
                    ['id' => 'water-heater-repair', 'name' => 'Water Heater Repair', 'status' => 'not_evaluated', 'evidence' => ['authorized_profile.service_items']],
                    ['id' => 'toilet-repair', 'name' => 'Toilet Repair', 'status' => 'not_evaluated', 'evidence' => ['authorized_profile.service_items']],
                ],
                'candidate_offerings' => [
                    ['id' => 'tankless-installation', 'name' => 'Tankless Water Heater Installation', 'status' => 'market_opportunity', 'evidence' => ['search_demand']],
                ],
            ],
            'search_demand' => [
                'acquisition_keywords' => [
                    ['keyword' => 'water heater repair Chicago', 'intent' => 'commercial', 'search_volume_local' => 320, 'search_volume_national' => null, 'requires_confirmation' => false],
                    ['keyword' => 'tankless water heater installation Chicago', 'intent' => 'commercial', 'search_volume_local' => $candidateDemandVolume, 'search_volume_national' => null, 'requires_confirmation' => true],
                ],
                'service_keyword_intelligence' => [
                    'by_service' => [
                        ['offering' => 'Water Heater Repair', 'keywords' => ['water heater repair Chicago']],
                    ],
                    'by_keyword' => [
                        'water heater repair Chicago' => ['offering' => 'Water Heater Repair', 'relation' => 'confirmed_offering'],
                    ],
                ],
            ],
            'competitor_intelligence' => [
                'gap_opportunities' => [
                    [
                        'offering' => 'Water Heater Repair',
                        'offering_id' => 'water-heater-repair',
                        'strongest_keyword' => 'water heater repair Chicago',
                        'strongest_competitor' => 'Rescue Plumbing',
                        'action' => 'Prioritise water heater repair visibility.',
                        'target_top_three_share' => 0,
                        'competitor_top_three_share' => 63.3,
                        'measurement_status' => 'measured',
                    ],
                ],
                'unmeasured_offerings' => [
                    ['offering' => 'Toilet Repair', 'offering_id' => 'toilet-repair', 'measurement' => 'lacking_keyword_evidence'],
                ],
                'strengths' => [],
            ],
            'website_evidence' => ['pages' => []],
            'source_comparison' => [],
            'opportunities' => [],
        ]);

        return $report;
    }
}
