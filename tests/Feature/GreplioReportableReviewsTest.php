<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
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

    public function test_best_matching_category_always_returns_one_of_seven(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        // Rating-only
        $ratingOnly = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'metadata' => ['best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL, 'category_match_strength' => 'very_weak', 'report_success_chance' => ReviewReportSuccessChance::VERY_LOW],
        ]);
        $this->assertSame('Not helpful', $ratingOnly->bestMatchingGoogleCategoryLabel());
        $this->assertTrue(in_array($ratingOnly->bestMatchingGoogleCategory(), array_keys(GoogleReviewReportCategory::options()), true));

        // Food complaint
        $food = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 2, 'review_text' => 'Cold food'])->id,
            'rating' => 2,
            'metadata' => ['best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL, 'category_match_strength' => 'very_weak', 'report_success_chance' => ReviewReportSuccessChance::VERY_LOW],
        ]);
        $this->assertTrue(in_array($food->bestMatchingGoogleCategory(), array_keys(GoogleReviewReportCategory::options()), true));

        // Profanity
        $profanity = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'profanity',
            'metadata' => ['category_gate_passed' => true, 'best_matching_google_category' => 'profanity', 'category_match_strength' => 'strong', 'report_success_chance' => ReviewReportSuccessChance::HIGH],
        ]);
        $this->assertSame('Profanity', $profanity->bestMatchingGoogleCategoryLabel());

        // Personal information
        $personal = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'personal_information',
            'metadata' => ['category_gate_passed' => true, 'best_matching_google_category' => 'personal_information', 'category_match_strength' => 'strong', 'report_success_chance' => ReviewReportSuccessChance::HIGH],
        ]);
        $this->assertSame('Personal information', $personal->bestMatchingGoogleCategoryLabel());

        // Bullying
        $bullying = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'bullying_or_harassment',
            'metadata' => ['category_gate_passed' => true, 'best_matching_google_category' => 'bullying_or_harassment', 'category_match_strength' => 'strong', 'report_success_chance' => ReviewReportSuccessChance::HIGH],
        ]);
        $this->assertSame('Bullying or harassment', $bullying->bestMatchingGoogleCategoryLabel());

        // Low quality
        $lowQuality = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'low_quality_information',
            'metadata' => ['category_gate_passed' => true, 'best_matching_google_category' => 'low_quality_information', 'category_match_strength' => 'strong', 'report_success_chance' => ReviewReportSuccessChance::HIGH],
        ]);
        $this->assertSame('Low quality information', $lowQuality->bestMatchingGoogleCategoryLabel());

        // Discrimination
        $disc = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'discrimination_or_hate_speech',
            'metadata' => ['category_gate_passed' => true, 'best_matching_google_category' => 'discrimination_or_hate_speech', 'category_match_strength' => 'strong', 'report_success_chance' => ReviewReportSuccessChance::HIGH],
        ]);
        $this->assertSame('Discrimination or hate speech', $disc->bestMatchingGoogleCategoryLabel());

        // Harmful
        $harmful = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'harmful',
            'metadata' => ['category_gate_passed' => true, 'best_matching_google_category' => 'harmful', 'category_match_strength' => 'strong', 'report_success_chance' => ReviewReportSuccessChance::HIGH],
        ]);
        $this->assertSame('Harmful', $harmful->bestMatchingGoogleCategoryLabel());
    }

    public function test_rating_only_maps_to_not_helpful_very_weak(): void
    {
        $tenant = $this->createTenant();
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            'evidence_snippets' => ['Rating-only review; no visible text showing a Google policy violation.'],
            'metadata' => [
                'best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL,
                'category_match_strength' => 'very_weak',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 5,
            ],
        ]);

        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
        $this->assertSame('Very weak', $analysis->categoryMatchStrengthLabel());
        $this->assertSame('Very low', $analysis->reportChanceLabel());
    }

    public function test_personal_attack_maps_to_bullying_or_harassment(): void
    {
        $tenant = $this->createTenant();
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'recommended_policy_category' => 'bullying_or_harassment',
            'metadata' => [
                'category_gate_passed' => true,
                'best_matching_google_category' => 'bullying_or_harassment',
                'category_match_strength' => 'strong',
                'report_success_chance' => ReviewReportSuccessChance::HIGH,
                'report_chance_score' => 85,
            ],
        ]);

        $this->assertSame('Bullying or harassment', $analysis->bestMatchingGoogleCategoryLabel());
        $this->assertSame('Strong', $analysis->categoryMatchStrengthLabel());
    }

    public function test_no_visible_no_matching_category_or_none(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $scenarios = [
            ['status' => ReviewReportabilityStatus::NOT_REPORTABLE, 'metadata' => ['best_matching_google_category' => 'not_helpful', 'category_match_strength' => 'very_weak', 'report_success_chance' => ReviewReportSuccessChance::VERY_LOW]],
            ['status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW, 'metadata' => ['best_matching_google_category' => 'low_quality_information', 'category_match_strength' => 'weak', 'report_success_chance' => ReviewReportSuccessChance::LOW, 'category_gate_rejected' => true]],
            ['review_id' => Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 1, 'review_text' => 'bad'])->id, 'rating' => 1, 'status' => ReviewReportabilityStatus::NOT_REPORTABLE, 'metadata' => ['best_matching_google_category' => 'not_helpful', 'category_match_strength' => 'very_weak', 'report_success_chance' => ReviewReportSuccessChance::VERY_LOW]],
        ];

        foreach ($scenarios as $attrs) {
            $analysis = ReviewReportabilityAnalysis::factory()->create(array_merge(['tenant_id' => $tenant->id], $attrs));
            $this->assertNotSame('None', $analysis->reportChanceLabel());
            $this->assertNotSame('No matching category', $analysis->bestMatchingGoogleCategoryLabel());
            $this->assertNotSame('No clear category', $analysis->bestMatchingGoogleCategoryLabel());
            $this->assertTrue(in_array($analysis->bestMatchingGoogleCategory(), array_keys(GoogleReviewReportCategory::options()), true));
        }
    }

    public function test_visible_queue_classification(): void
    {
        $tenant = $this->createTenant();
        $best = ReviewReportabilityAnalysis::factory()->create(['tenant_id' => $tenant->id, 'metadata' => ['category_gate_passed' => true, 'report_success_chance' => ReviewReportSuccessChance::HIGH]]);
        $this->assertSame('best_candidates', $best->visibleQueue());
        $possible = ReviewReportabilityAnalysis::factory()->create(['tenant_id' => $tenant->id, 'metadata' => ['category_gate_rejected' => true, 'report_success_chance' => ReviewReportSuccessChance::LOW]]);
        $this->assertSame('possible', $possible->visibleQueue());
        $unlikely = ReviewReportabilityAnalysis::factory()->create(['tenant_id' => $tenant->id, 'metadata' => ['report_success_chance' => ReviewReportSuccessChance::VERY_LOW]]);
        $this->assertSame('unlikely', $unlikely->visibleQueue());
    }

    public function test_food_service_complaint_maps_to_not_helpful(): void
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
            'rating' => 2,
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_reservation_wait_time_complaint_maps_to_not_helpful(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'We had a reservation but still waited 45 minutes for a table.',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_rating_only_maps_to_not_helpful(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => '',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_gibberish_repetitive_maps_to_low_quality_information(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'bad bad bad bad bad bad bad bad',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('low_quality_information', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Low quality information', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_off_topic_maps_to_low_quality_information(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'This is the wrong business. I was talking about somewhere else.',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('low_quality_information', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Low quality information', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_ads_promotional_maps_to_low_quality_information(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 5,
                'review_text' => 'Check out my restaurant instead! Use my promo code for a discount.',
            ])->id,
            'rating' => 5,
        ]);

        $this->assertSame('low_quality_information', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Low quality information', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_score_varies_by_scenario(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $low = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 1, 'review_text' => 'Worst ever.'])->id,
            'rating' => 1, 'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => ['category_gate_rejected' => true, 'rejected_category' => 'low_quality_information', 'report_success_chance' => ReviewReportSuccessChance::LOW, 'report_chance_score' => 42],
        ]);
        $this->assertGreaterThanOrEqual(26, $low->reportChanceScore());
        $this->assertLessThanOrEqual(50, $low->reportChanceScore());

        $veryLow = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 2, 'review_text' => 'Cold food.'])->id,
            'rating' => 2, 'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'metadata' => ['report_success_chance' => ReviewReportSuccessChance::VERY_LOW, 'report_chance_score' => 15],
        ]);
        $this->assertLessThanOrEqual(25, $veryLow->reportChanceScore());
        $this->assertNotEquals($low->reportChanceScore(), $veryLow->reportChanceScore());
    }
}
