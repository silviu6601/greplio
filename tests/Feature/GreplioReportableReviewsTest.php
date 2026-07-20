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
    }

    public function test_every_analyzed_review_has_score_1_to_100(): void
    {
        $tenant = $this->createTenant();
        $chances = [ReviewReportSuccessChance::HIGH, ReviewReportSuccessChance::MEDIUM, ReviewReportSuccessChance::LOW, ReviewReportSuccessChance::VERY_LOW, ReviewReportSuccessChance::NONE];

        foreach ($chances as $chance) {
            $analysis = ReviewReportabilityAnalysis::factory()->create([
                'tenant_id' => $tenant->id,
                'metadata' => ['report_success_chance' => $chance],
            ]);
            $score = $analysis->reportChanceScore();
            $this->assertGreaterThanOrEqual(1, $score);
            $this->assertLessThanOrEqual(100, $score);
        }
    }

    public function test_high_and_medium_require_confirmed_category(): void
    {
        $tenant = $this->createTenant();

        $noCategory = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => null,
            'metadata' => ['category_gate_passed' => true, 'category_gate_rejected' => false],
        ]);
        $this->assertNotSame('High', $noCategory->reportChanceLabel());
        $this->assertNull($noCategory->confirmedGoogleReportCategoryLabel());

        $withCategory = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => 'profanity',
            'evidence_snippets' => ['Review contains profanity.'],
            'suggested_report_note' => 'Note.',
            'metadata' => [
                'category_gate_passed' => true,
                'category_gate_rejected' => false,
                'report_success_chance' => ReviewReportSuccessChance::HIGH,
                'report_chance_score' => 85,
            ],
        ]);
        $this->assertSame('High', $withCategory->reportChanceLabel());
        $this->assertSame('confirmed', $withCategory->suggestedReportCategoryConfidence());
        $this->assertNotNull($withCategory->confirmedGoogleReportCategoryLabel());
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
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 5,
            ],
        ]);

        $this->assertSame('Very low', $analysis->reportChanceLabel());
        $this->assertGreaterThanOrEqual(5, $analysis->reportChanceScore());
        $this->assertLessThanOrEqual(15, $analysis->reportChanceScore());
        $this->assertStringContainsString('Rating-only', $analysis->evidenceSummary());
    }

    public function test_gate_rejected_shows_weak_suggested_category(): void
    {
        $tenant = $this->createTenant();
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'recommended_policy_category' => null,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'rejected_category' => 'bullying_or_harassment',
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 42,
            ],
        ]);

        $this->assertContains($analysis->reportChanceLabel(), ['Low', 'Very low']);
        $this->assertSame('possible', $analysis->visibleQueue());
        $this->assertSame('weak', $analysis->suggestedReportCategoryConfidence());
        $this->assertStringContainsString('weak match', $analysis->suggestedReportCategoryLabel());
    }

    public function test_normal_complaint_visible_as_very_low(): void
    {
        $tenant = $this->createTenant();
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'recommended_policy_category' => null,
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        $this->assertNotSame('None', $analysis->reportChanceLabel());
        $this->assertSame('unlikely', $analysis->visibleQueue());
        $this->assertStringContainsString('No clear category', $analysis->suggestedReportCategoryLabel());
    }

    public function test_suggested_category_confirmed_vs_weak_vs_none(): void
    {
        $tenant = $this->createTenant();

        $confirmed = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'profanity',
            'metadata' => [
                'category_gate_passed' => true,
                'category_gate_rejected' => false,
                'report_success_chance' => ReviewReportSuccessChance::HIGH,
            ],
        ]);
        $this->assertSame('Profanity', $confirmed->suggestedReportCategoryLabel());
        $this->assertSame('confirmed', $confirmed->suggestedReportCategoryConfidence());

        $weak = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'rejected_category' => 'low_quality_information',
                'report_success_chance' => ReviewReportSuccessChance::LOW,
            ],
        ]);
        $this->assertStringContainsString('weak match', $weak->suggestedReportCategoryLabel());
        $this->assertSame('weak', $weak->suggestedReportCategoryConfidence());

        $none = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'metadata' => [
                'category_gate_rejected' => false,
                'category_gate_passed' => false,
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
            ],
        ]);
        $this->assertSame('No clear category', $none->suggestedReportCategoryLabel());
        $this->assertNull($none->suggestedReportCategoryConfidence());
    }

    public function test_evidence_specific_for_food_complaint(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 2,
                'review_text' => 'The food was cold and the service was terrible.',
            ])->id,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        $this->assertStringContainsString('customer experience', $analysis->evidenceSummary());
    }

    public function test_evidence_specific_for_positive_review(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 4,
                'review_text' => 'Great place!',
            ])->id,
            'rating' => 4,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 5,
            ],
        ]);

        $this->assertStringContainsString('Positive', $analysis->evidenceSummary());
    }

    public function test_score_varies_by_scenario(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $low = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'Worst ever.',
            ])->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'rejected_category' => 'low_quality_information',
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 42,
            ],
        ]);
        $this->assertGreaterThanOrEqual(26, $low->reportChanceScore());
        $this->assertLessThanOrEqual(50, $low->reportChanceScore());

        $veryLow = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 2,
                'review_text' => 'Cold food.',
            ])->id,
            'rating' => 2,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);
        $this->assertGreaterThanOrEqual(1, $veryLow->reportChanceScore());
        $this->assertLessThanOrEqual(25, $veryLow->reportChanceScore());

        $this->assertNotEquals($low->reportChanceScore(), $veryLow->reportChanceScore());
    }

    public function test_visible_queue_classification(): void
    {
        $tenant = $this->createTenant();

        $best = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'profanity',
            'metadata' => [
                'category_gate_passed' => true,
                'report_success_chance' => ReviewReportSuccessChance::HIGH,
            ],
        ]);
        $this->assertSame('best_candidates', $best->visibleQueue());

        $possible = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'metadata' => [
                'category_gate_rejected' => true,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
            ],
        ]);
        $this->assertSame('possible', $possible->visibleQueue());

        $unlikely = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
            ],
        ]);
        $this->assertSame('unlikely', $unlikely->visibleQueue());
    }
}
