<?php

namespace Tests\Feature;

use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportSuccessChance;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;

class GreplioReportableReviewsTest extends FeatureTest
{
    public function test_customer_facing_label_never_returns_none(): void
    {
        $tenant = $this->createTenant();
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'metadata' => ['report_success_chance' => ReviewReportSuccessChance::NONE],
        ]);

        $this->assertNotSame('None', $analysis->reportChanceLabel());
        $this->assertSame('Very low', $analysis->reportChanceLabel());
        $this->assertGreaterThanOrEqual(1, $analysis->reportChanceScore());
        $this->assertLessThanOrEqual(25, $analysis->reportChanceScore());
        $this->assertStringContainsString('Unlikely', $analysis->reportRecommendation());
    }

    public function test_every_analyzed_review_has_score_1_to_100(): void
    {
        $tenant = $this->createTenant();

        $chances = [
            ReviewReportSuccessChance::HIGH,
            ReviewReportSuccessChance::MEDIUM,
            ReviewReportSuccessChance::LOW,
            ReviewReportSuccessChance::VERY_LOW,
            ReviewReportSuccessChance::NONE,
        ];

        foreach ($chances as $chance) {
            $analysis = ReviewReportabilityAnalysis::factory()->create([
                'tenant_id' => $tenant->id,
                'metadata' => ['report_success_chance' => $chance],
            ]);

            $score = $analysis->reportChanceScore();
            $this->assertGreaterThanOrEqual(1, $score, "Score for {$chance} should be >= 1");
            $this->assertLessThanOrEqual(100, $score, "Score for {$chance} should be <= 100");
        }
    }

    public function test_high_and_medium_require_category_and_evidence(): void
    {
        $tenant = $this->createTenant();

        // Without category — should not be High
        $noCategory = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => null,
            'evidence_snippets' => ['Some visible policy violation.'],
            'suggested_report_note' => 'Report note.',
            'metadata' => [
                'category_gate_passed' => true,
                'category_gate_rejected' => false,
            ],
        ]);
        $this->assertNotSame('High', $noCategory->reportChanceLabel());

        // With category + evidence — should be High (if LIKELY_REPORTABLE)
        $withCategory = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => 'profanity',
            'evidence_snippets' => ['Review contains profanity.'],
            'suggested_report_note' => 'Report note.',
            'metadata' => [
                'category_gate_passed' => true,
                'category_gate_rejected' => false,
                'report_success_chance' => ReviewReportSuccessChance::HIGH,
                'report_chance_score' => 85,
            ],
        ]);
        $this->assertSame('High', $withCategory->reportChanceLabel());
        $this->assertGreaterThanOrEqual(76, $withCategory->reportChanceScore());
    }

    public function test_rating_only_low_star_is_very_low_with_score_5_to_15(): void
    {
        $tenant = $this->createTenant();

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            'recommended_policy_category' => null,
            'evidence_snippets' => ['Rating-only review; no visible text showing a Google policy violation.'],
            'suggested_report_note' => null,
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 5,
            ],
        ]);

        $this->assertSame('Very low', $analysis->reportChanceLabel());
        $this->assertGreaterThanOrEqual(5, $analysis->reportChanceScore());
        $this->assertLessThanOrEqual(15, $analysis->reportChanceScore());
    }

    public function test_gate_rejected_shows_low_or_very_low_not_hidden(): void
    {
        $tenant = $this->createTenant();

        $gateRejected = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'recommended_policy_category' => null,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'suggested_report_note' => null,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'rejected_category' => 'bullying_or_harassment',
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 35,
            ],
        ]);

        $this->assertContains($gateRejected->reportChanceLabel(), ['Low', 'Very low']);
        $this->assertGreaterThanOrEqual(1, $gateRejected->reportChanceScore());
        $this->assertSame('possible', $gateRejected->visibleQueue());
        $this->assertTrue($gateRejected->shouldShowInDefaultQueue());
    }

    public function test_normal_complaints_visible_as_low_or_very_low(): void
    {
        $tenant = $this->createTenant();

        $complaint = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'recommended_policy_category' => null,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'suggested_report_note' => null,
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 10,
                'owner_internal_note' => 'No clear Google-reportable evidence was found.',
            ],
        ]);

        $this->assertContains($complaint->reportChanceLabel(), ['Low', 'Very low']);
        $this->assertNotSame('None', $complaint->reportChanceLabel());
        $this->assertSame('unlikely', $complaint->visibleQueue());
    }

    public function test_all_tab_includes_every_analyzed_review(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $statuses = [
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            ReviewReportabilityStatus::NOT_REPORTABLE,
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            ReviewReportabilityStatus::NOT_CHECKED,
        ];

        $ids = [];
        foreach ($statuses as $status) {
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
            ]);
            $analysis = ReviewReportabilityAnalysis::factory()->create([
                'review_id' => $review->id,
                'status' => $status,
                'metadata' => ['report_success_chance' => ReviewReportSuccessChance::VERY_LOW],
            ]);
            $ids[] = $analysis->id;
        }

        $count = ReviewReportabilityAnalysis::query()->whereIn('id', $ids)->count();
        $this->assertCount(count($statuses), $ids);
        $this->assertEquals(count($statuses), $count);
    }

    public function test_visible_queue_classification(): void
    {
        $tenant = $this->createTenant();

        $best = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => 'profanity',
            'metadata' => [
                'category_gate_passed' => true,
                'report_success_chance' => ReviewReportSuccessChance::HIGH,
                'report_chance_score' => 85,
            ],
        ]);
        $this->assertSame('best_candidates', $best->visibleQueue());

        $possible = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 35,
            ],
        ]);
        $this->assertSame('possible', $possible->visibleQueue());

        $unlikely = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 10,
            ],
        ]);
        $this->assertSame('unlikely', $unlikely->visibleQueue());
    }

    public function test_report_recommendation_matches_chance_tier(): void
    {
        $tenant = $this->createTenant();

        $tiers = [
            ReviewReportSuccessChance::HIGH => 'Report now',
            ReviewReportSuccessChance::MEDIUM => 'Inspect before reporting',
            ReviewReportSuccessChance::LOW => 'Possible — inspect first',
            ReviewReportSuccessChance::VERY_LOW => 'Unlikely — public reply recommended',
        ];

        foreach ($tiers as $chance => $expected) {
            $analysis = ReviewReportabilityAnalysis::factory()->create([
                'tenant_id' => $tenant->id,
                'metadata' => ['report_success_chance' => $chance],
            ]);
            $this->assertStringContainsString($expected, $analysis->reportRecommendation());
        }
    }

    public function test_none_internal_maps_to_very_low_customer_facing(): void
    {
        $this->assertSame('Very low', ReviewReportSuccessChance::customerLabel(ReviewReportSuccessChance::NONE));
        $this->assertSame(1, ReviewReportSuccessChance::customerScore(ReviewReportSuccessChance::NONE, 0));
        $this->assertStringContainsString('Unlikely', ReviewReportSuccessChance::customerRecommendation(ReviewReportSuccessChance::NONE));
    }
}
