<?php

namespace Tests\Unit;

use App\Models\ProspectReport;
use App\Services\Prospects\KeywordIntelligenceService;
use App\Services\Prospects\PreparedWorkReadiness;
use App\Services\Prospects\ProfileReadinessScore;
use App\Services\Prospects\ProspectReportPresentation;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Final premium-audit corrections: readiness, capability honesty, checklist,
 * methodology, review evidence, keyword seeding and legend parity.
 */
class FinalAuditCorrectionsTest extends TestCase
{
    private function sparseReport(): ProspectReport
    {
        return new ProspectReport([
            'business_name' => 'La Umbreluțe',
            'category' => 'Bar',
            'address' => 'Bulevardul Dacia, Iași',
            'audit_mode' => 'public',
            'business_snapshot' => [
                'category' => 'Bar', 'description' => null, 'services' => [], 'phone' => null, 'website' => null,
                'rating' => 3.8, 'review_count' => 41, 'total_photos' => 2, 'additional_categories' => [],
                'capability_matrix' => ['public_observation' => 'available'],
                'unavailable_attributes' => ['accessibility' => ['has_wheelchair_accessible_parking']],
                'rating_distribution' => ['1' => 6, '2' => 3, '3' => 6, '4' => 5, '5' => 21],
            ],
            'competitor_comparison' => ['competitors' => [['name' => 'A', 'rating' => 4.5, 'review_count' => 1000, 'category' => 'Bar']], 'review_count' => ['competitor_median' => 1073]],
            'prepared_work' => ['description' => ['text' => null, 'status' => 'ready_for_approval']],
        ]);
    }

    public function test_description_is_never_ready_without_an_actual_draft(): void
    {
        $states = app(PreparedWorkReadiness::class)->artifactStates(['description' => ['text' => null, 'status' => 'ready_for_approval']]);
        $this->assertSame('information_needed', $states['description']['state']);

        $states = app(PreparedWorkReadiness::class)->artifactStates(['description' => ['text' => str_repeat('Draft. ', 50), 'status' => 'ready_for_approval']]);
        $this->assertSame('ready_for_approval', $states['description']['state']);
    }

    public function test_opportunities_inherit_artifact_state_and_capabilities(): void
    {
        $readiness = app(PreparedWorkReadiness::class);
        $opportunities = $readiness->opportunities([
            ['title' => 'Add a clear business description', 'improvement' => 'Publish the prepared description after owner approval', 'greplio_can_help' => 'The prepared description is ready for owner approval before publication.', 'requires_confirmation' => false],
            ['title' => 'Verify publicly visible opening hours', 'improvement' => 'x', 'greplio_can_help' => 'I can update hours.'],
        ], ['description' => ['text' => null], 'review_invitation' => ['text' => 'x']]);

        $this->assertStringNotContainsString('ready for owner approval', $opportunities[0]['greplio_can_help']);
        $this->assertTrue($opportunities[0]['requires_confirmation']);
        $this->assertNull($opportunities[0]['improvement']);
        $this->assertStringContainsString('not available yet', $opportunities[1]['greplio_can_help']);
    }

    public function test_growth_plan_does_not_promise_automatic_edits_or_reschedule_prepared_invitation(): void
    {
        $plan = app(PreparedWorkReadiness::class)->growthPlan([[
            'week' => 3,
            'detail' => "I'll update the publicly visible opening hours to the times you confirmed. I'll upload the photos you supplied to your profile. I'll draft a neutral invitation you can send to every eligible customer.",
        ]], ['review_invitation' => ['text' => 'Thank you']]);

        $detail = $plan[0]['detail'];
        $this->assertStringNotContainsString("I'll update the publicly", $detail);
        $this->assertStringNotContainsString("I'll upload", $detail);
        $this->assertStringNotContainsString("I'll draft a neutral invitation", $detail);
        $this->assertStringContainsString('already prepared', $detail);
        $this->assertStringContainsString('not available yet', $detail);
    }

    public function test_profile_checklist_is_readable_and_honest(): void
    {
        $findings = app(ProspectReportPresentation::class)->profileFindings($this->sparseReport());
        $labels = array_column($findings['checklist'], 'field');
        foreach (['Primary category', 'Business description', 'Services', 'Products', 'Opening hours', 'Special and holiday hours', 'Phone number', 'Website', 'Service area', 'Accessibility', 'Photos', 'Videos', 'Reviews', 'Google posts', 'Offers', 'Events'] as $expected) {
            $this->assertContains($expected, $labels);
        }

        $encoded = json_encode($findings['checklist']);
        $this->assertStringNotContainsString('has_wheelchair', (string) $encoded);

        $byField = array_column($findings['checklist'], null, 'field');
        $this->assertSame('not_found', $byField['Business description']['state']);
        $this->assertSame('Confirm your actual schedule', $byField['Opening hours']['owner_action']);
        $this->assertSame('unsupported', $byField['Products']['state']);
        $this->assertStringContainsString('Wheelchair', (string) $byField['Accessibility']['value']);
    }

    public function test_score_methodology_explains_photos_reputation_and_coverage(): void
    {
        $result = app(ProfileReadinessScore::class)->compute($this->sparseReport());
        $m = $result['methodology'];
        $rows = array_column($m['rows'], null, 'label');

        $this->assertSame(8, $result['methodology_version']);
        $this->assertStringContainsString('Coverage signal', $rows['Photos']['basis']);
        $this->assertStringContainsString('60%', $rows['Reviews and reputation']['basis']);
        $this->assertStringContainsString('% evidence coverage', $m['coverage']);
        $this->assertStringContainsString('not directly comparable', $m['version_note']);
    }

    public function test_review_evidence_explanation_is_canonical_and_does_not_call_aggregate_a_sample(): void
    {
        $activity = app(ProspectReportPresentation::class)->reviewsActivity($this->sparseReport());

        $this->assertStringContainsString('covers all 41 ratings', $activity['explanation']);
        $this->assertStringContainsString('not a sample', $activity['explanation']);
    }

    public function test_tracking_intent_and_explanation_are_english(): void
    {
        $report = $this->sparseReport();
        $report->search_demand = ['geo_tracking_candidates' => [[
            'keyword' => 'baruri în Iași',
            'intent' => 'descoperire/comparare',
            'why_it_matters' => 'descoperire/comparare — utilizatorul caută lista de baruri',
        ]]];
        $row = app(ProspectReportPresentation::class)->trackingKeywords($report)[0];

        $this->assertSame('baruri în Iași', $row['keyword']);
        $this->assertSame('Discovery / Comparison', $row['intent']);
        $this->assertStringNotContainsString('utilizatorul', (string) $row['why']);
    }

    public function test_keyword_seeds_use_local_customer_searches_not_just_the_bare_category(): void
    {
        $method = new ReflectionMethod(KeywordIntelligenceService::class, 'seeds');
        $method->setAccessible(true);
        $seeds = $method->invoke(app(KeywordIntelligenceService::class), ['category' => 'Bar'], 'Iași', ['baruri în Iași', ['query' => 'bar în Iași']]);

        $this->assertSame('baruri în Iași', $seeds[0]);
        $this->assertContains('Bar Iași', $seeds);
        $this->assertContains('Bar', $seeds);
    }

    public function test_unit_conversion_candidates_are_excluded(): void
    {
        $method = new ReflectionMethod(KeywordIntelligenceService::class, 'deterministicExclusion');
        $method->setAccessible(true);
        $result = $method->invoke(app(KeywordIntelligenceService::class), ['keyword' => 'bar to psi', 'is_another_language' => false, 'intent' => 'informational'], 'La Umbreluțe');

        $this->assertSame('unrelated', $result['classification']);
    }

    public function test_heatmap_legend_matches_cell_colours_and_depth(): void
    {
        $legend = app(ProspectReportPresentation::class)->heatmapLegend(20);
        $labels = implode(' | ', array_column($legend, 'label'));

        foreach (['Excellent visibility', 'Good visibility', 'Limited visibility', 'Not found within the sampled top 20', 'Not measured'] as $expected) {
            $this->assertStringContainsString($expected, $labels);
        }

        $this->assertSame('#15803d', $legend[0]['bg']);
    }

    public function test_logo_is_not_the_template_brand(): void
    {
        $this->assertStringNotContainsString('Tech Stack', (string) file_get_contents(resource_path('views/components/layouts/app/navigation-links.blade.php')));
        $this->assertLessThan(8000, filesize(public_path('images/logo-light.png')), 'Logo must be the Greplio wordmark, not the template logo.');
    }

    public function test_public_plan_claims_only_existing_work_and_capabilities(): void
    {
        $readiness = app(PreparedWorkReadiness::class);
        $plan = $readiness->publicPlan(['photo_shot_list' => ['Exterior'], 'review_invitation' => ['text' => 'Thank you']], ['Opening hours', 'Phone number'], 41);
        $text = implode(' ', array_column($plan, 'detail'));

        $this->assertCount(4, $plan);
        $this->assertStringNotContainsString('draft I prepared', $text);
        $this->assertStringContainsString('monitoring is not running yet', $text);
        $this->assertStringContainsString('every eligible customer', $text);
        $this->assertSame('Opening hours are not shown in public data.', $readiness->evidenceWording('Opening hours are empty in the public snapshot.'));
        $this->assertSame('The description is empty.', $readiness->evidenceWording('The description is empty.', true));
    }
}
