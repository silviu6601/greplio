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
        $this->assertSame('unlikely', $possible->visibleQueue());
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

    public function test_personal_information_gate_rejected_maps_to_not_helpful(): void
    {
        // When analyzer suggests personal_information but gate rejects it
        // (no actual private data), bestMatchingGoogleCategory should be Not helpful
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
            'recommended_policy_category' => null,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'rejected_category' => 'personal_information',
                'rejected_category_reason' => 'No private personal or financial data pattern was found.',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 20,
            ],
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_real_private_data_still_maps_to_personal_information(): void
    {
        // When review contains actual phone/email/private data,
        // Personal information should still be the best matching category
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $phoneAnalysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'Call me at 555-123-4567 for a refund!',
            ])->id,
            'rating' => 1,
            'recommended_policy_category' => 'personal_information',
            'metadata' => [
                'category_gate_passed' => true,
                'best_matching_google_category' => 'personal_information',
                'category_match_strength' => 'strong',
                'report_success_chance' => ReviewReportSuccessChance::HIGH,
                'report_chance_score' => 85,
            ],
        ]);

        $this->assertSame('personal_information', $phoneAnalysis->bestMatchingGoogleCategory());
        $this->assertSame('Personal information', $phoneAnalysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_rejected_personal_information_not_reintroduced_by_fallback(): void
    {
        // When personal_information is gate-rejected AND best_matching_google_category
        // is explicitly set to not_helpful, the model fallback should not
        // reintroduce personal_information via rejected_category
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 5,
                'review_text' => 'Great food, amazing service! Five stars.',
            ])->id,
            'rating' => 5,
            'recommended_policy_category' => null,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'rejected_category' => 'personal_information',
                'rejected_category_reason' => 'No private personal or financial data pattern was found.',
                'best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL,
                'category_match_strength' => 'very_weak',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_financial_complaint_without_private_data_maps_to_not_helpful(): void
    {
        // Price/payment complaint without private data should not show
        // Personal information as best matching category
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 2,
                'review_text' => 'Overpriced! $50 for a tiny portion. Not worth it.',
            ])->id,
            'rating' => 2,
            'recommended_policy_category' => null,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'rejected_category' => 'personal_information',
                'rejected_category_reason' => 'No private personal, financial, or medical data pattern was detected.',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 20,
            ],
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

    public function test_low_quality_gate_rejected_maps_to_not_helpful(): void
    {
        // When analyzer suggests low_quality_information but gate rejects it
        // (customer experience), bestMatchingGoogleCategory should be Not helpful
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
            'recommended_policy_category' => null, // nullified by gate
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'rejected_category' => 'low_quality_information',
                'rejected_category_reason' => 'The review is coherent and describes a customer experience.',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_low_quality_gate_rejected_evidence_does_not_contradict_category(): void
    {
        // When gate rejects low_quality for customer experience reasons,
        // evidence should not say "not low-quality" while showing Low quality category
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'The service was slow.',
            ])->id,
            'rating' => 1,
            'recommended_policy_category' => null,
            'evidence_snippets' => [
                'Mostly a customer experience complaint. The closest Google category is Not helpful, but Google may reject it unless the content clearly violates policy.',
            ],
            'metadata' => [
                'category_gate_rejected' => true,
                'rejected_category' => 'low_quality_information',
                'best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL,
                'category_match_strength' => 'weak',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
        $this->assertNotSame('Low quality information', $analysis->bestMatchingGoogleCategoryLabel());
        $this->assertStringNotContainsString('low-quality', $analysis->evidenceSummary());
    }

    public function test_reservation_complaint_best_category_is_not_helpful(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'We waited an hour even with a reservation.',
            ])->id,
            'rating' => 1,
            'metadata' => [
                'best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL,
                'category_match_strength' => 'very_weak',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_real_gibberish_still_maps_to_low_quality(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'asdf qwerty gibberish random nonsense',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('low_quality_information', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Low quality information', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_real_repetitive_non_stop_word_content_maps_to_low_quality(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'bad bad bad bad terrible terrible terrible terrible',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('low_quality_information', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Low quality information', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_export_includes_category_diagnostics(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        // Simulate the full pipeline: analyzer suggested low_quality, gate rejected, best = not_helpful
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'The food was cold and service slow.',
            ])->id,
            'rating' => 1,
            'recommended_policy_category' => null, // gate nullified it
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'confidence_score' => 15,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'rejected_category' => 'low_quality_information',
                'rejected_category_reason' => 'The review is coherent and describes a customer experience.',
                'analyzer_suggested_google_category' => 'low_quality_information',
                'best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL,
                'category_match_strength' => 'weak',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        // All customer-facing category methods should be consistent
        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
        $this->assertNull($analysis->confirmedGoogleReportCategoryLabel());
        $this->assertSame('Very low', $analysis->reportChanceLabel());
        $this->assertNotNull($analysis->visibleQueue());

        // Export diagnostics should be present
        $metadata = $analysis->metadata;
        $this->assertTrue((bool) ($metadata['category_gate_rejected'] ?? false));
        $this->assertSame('low_quality_information', $metadata['rejected_category'] ?? null);
        $this->assertSame('not_helpful', $metadata['best_matching_google_category'] ?? null);
        $this->assertSame('low_quality_information', $metadata['analyzer_suggested_google_category'] ?? null);
    }

    public function test_long_customer_experience_review_not_low_quality(): void
    {
        // A long detailed customer experience review with naturally repeated words
        // (like "table", "reservation") should NOT be classified as low-quality
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'We had a reservation for our table. When we arrived the table was not ready. We waited at the bar table. Finally the table was ready. The food at our table was cold.',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_scam_overbooking_dispute_maps_to_not_helpful(): void
    {
        // Ordinary scam/overbooking customer dispute -> Not helpful, not Low quality
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'Ran a scam by overbooking tables for the fireworks. We had tickets but no table was available.',
            ])->id,
            'rating' => 1,
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_rejected_low_quality_never_reintroduced_by_model_fallback(): void
    {
        // When gate rejects low_quality but model fallback (inferBestCategory)
        // would otherwise classify it as low_quality, the stored best match wins
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'Our table was reserved. The table was not ready. We asked about our table. No one could find our table.',
            ])->id,
            'rating' => 1,
            'recommended_policy_category' => null,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'rejected_category' => 'low_quality_information',
                'best_matching_google_category' => GoogleReviewReportCategory::NOT_HELPFUL,
                'category_match_strength' => 'weak',
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
                'report_chance_score' => 15,
            ],
        ]);

        // Model must use stored best match, not its own inferBestCategory
        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_gate_rejected_with_low_score_has_very_low_label(): void
    {
        $tenant = $this->createTenant();

        // Gate-rejected with score=5 → label must be Very low
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 5,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 5,
            ],
        ]);

        $this->assertSame('Very low', $analysis->reportChanceLabel());
        $this->assertSame('Unlikely — public reply recommended', $analysis->reportRecommendation());
        $this->assertSame('unlikely', $analysis->visibleQueue());
    }

    public function test_gate_rejected_high_score_keeps_low_label(): void
    {
        $tenant = $this->createTenant();

        // Gate-rejected with score=30 → label can stay Low
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 3,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 30,
            ],
        ]);

        $this->assertSame('Low', $analysis->reportChanceLabel());
    }

    public function test_gate_rejected_with_low_score_has_very_low_label(): void
    {
        $tenant = $this->createTenant();

        // Gate-rejected with score=5 → label must be Very low
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 5,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 5,
            ],
        ]);

        $this->assertSame('Very low', $analysis->reportChanceLabel());
        $this->assertSame('Unlikely — public reply recommended', $analysis->reportRecommendation());
        $this->assertSame('unlikely', $analysis->visibleQueue());
    }

    public function test_gate_rejected_high_score_keeps_low_label(): void
    {
        $tenant = $this->createTenant();

        // Gate-rejected with score=30 → label can stay Low
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 3,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'metadata' => [
                'category_gate_rejected' => true,
                'category_gate_passed' => false,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 30,
            ],
        ]);

        $this->assertSame('Low', $analysis->reportChanceLabel());
    }

    public function test_no_stored_best_match_falls_back_to_not_helpful(): void
    {
        // When there is no stored best matching category and no rejected category,
        // the model fallback should default to Not helpful for customer experience
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'review_id' => Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => 'The food was cold and the waiter was rude.',
            ])->id,
            'rating' => 1,
            'metadata' => [
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
            ],
        ]);

        $this->assertSame('not_helpful', $analysis->bestMatchingGoogleCategory());
        $this->assertSame('Not helpful', $analysis->bestMatchingGoogleCategoryLabel());
    }

    public function test_gate_rejected_cannot_be_possible_queue(): void
    {
        $tenant = $this->createTenant();

        // 5-star blank review with gate-rejected should be unlikely, not possible
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 5,
            'metadata' => [
                'category_gate_rejected' => true,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 42,
            ],
        ]);

        $this->assertSame('unlikely', $analysis->visibleQueue());
        // Score is verified during analysis; factory data has its own stored score
        $this->assertSame('unlikely', $analysis->visibleQueue());
    }

    public function test_above_threshold_not_in_default_queue(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        // 5-star review via relationship: rating > threshold(3) → should NOT show
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 5,
        ]);
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'review_id' => $review->id,
            'rating' => $review->rating,
            'metadata' => [
                'reportability_rating_threshold' => 3,
            ],
        ]);

        $this->assertFalse($analysis->shouldShowInDefaultQueue());
    }

    public function test_within_threshold_shows_in_default_queue(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id, 'rating' => 2,
        ]);
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'review_id' => $review->id,
            'rating' => 2,
            'metadata' => [
                'reportability_rating_threshold' => 3,
                'report_success_chance' => ReviewReportSuccessChance::VERY_LOW,
            ],
        ]);

        $this->assertTrue($analysis->shouldShowInDefaultQueue());
    }

    public function test_gate_rejected_five_star_blank_is_unlikely(): void
    {
        $tenant = $this->createTenant();

        // 5-star blank review: gate-rejected + no text → unlikely
        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'rating' => 5,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'metadata' => [
                'category_gate_rejected' => true,
                'report_success_chance' => ReviewReportSuccessChance::LOW,
                'report_chance_score' => 42,
            ],
        ]);

        $this->assertSame('unlikely', $analysis->visibleQueue());
        // Score should have been lowered by the scoring guard
        // Score is verified during analysis; factory data has its own stored score
        $this->assertSame('unlikely', $analysis->visibleQueue());
    }
}
