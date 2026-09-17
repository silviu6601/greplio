<?php

namespace Tests\Feature;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Schemas\ReviewRiskAlertInfolist;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use Filament\Facades\Filament;
use Livewire\Livewire;
use ReflectionClass;

class ReviewRiskAlertResourceTest extends FeatureTest
{
    /**
     * Step 26B.1 — the legacy Risk Alerts surface is the rollback path while
     * Customer Issues owns the customer workflow, so this suite exercises it
     * with the rollback switch off (the live customer route redirects instead).
     */
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.customer_issues.enabled', false);
    }

    public function test_duplicate_alerts_for_same_review_are_grouped_into_one_visible_row(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Unsafe billing experience and no follow-up.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $otherReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 3,
            'review_text' => 'Mediocre experience.',
            'reviewed_at' => now()->subHour(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $otherReview->id,
            'category' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $this->assertCount(2, $records);
    }

    public function test_grouped_row_deduplicates_repeated_signals(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Brand-damaging complaint about service.',
            'reviewed_at' => now()->subDay(),
        ]);

        // Create duplicate signal categories for same review
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $this->assertCount(1, $records);

        // Risk signals should be deduplicated internally
        $signals = $records->first()->getRiskSignalsAttribute();
        $this->assertCount(1, $signals, 'Duplicate signals should be deduplicated');
        $this->assertSame('Low rating', $signals[0]);
    }

    public function test_main_table_shows_only_one_biggest_risk_badge(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Scam operation with fraudulent billing.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'scam',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $this->assertCount(1, $records);

        $biggestRisk = $records->first()->getBiggestRiskAttribute();
        $this->assertSame('Service recovery risk', $biggestRisk, 'Scam text should map to Service recovery risk');

        // Secondary signals exist but not in main table
        $signals = $records->first()->getRiskSignalsAttribute();
        $this->assertGreaterThan(1, count($signals), 'Secondary signals still tracked internally');
    }

    public function test_biggest_risk_priority_chooses_compliance_over_low_rating(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Unsafe conditions and poor service.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'unsafe',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $biggestRisk = $records->first()->getBiggestRiskAttribute();
        $this->assertSame('Compliance concern', $biggestRisk, 'Safety keyword should override low rating');
    }

    public function test_escalation_needed_is_not_shown_as_customer_facing_biggest_risk(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'The staff was rude and unhelpful.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $biggestRisk = $review->riskAlerts()->first()->getBiggestRiskAttribute();
        // Should NOT show "Escalation needed" but instead "Staff/service risk"
        $this->assertNotSame('Escalation needed', $biggestRisk);
        $this->assertSame('Staff/service risk', $biggestRisk);
    }

    public function test_mild_review_great_view_service_might_be_better_is_not_high(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 3,
            'review_text' => 'Great view, service might be better.',
            'reviewed_at' => now()->subHour(),
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $biggestRisk = $alert->getBiggestRiskAttribute();
        $severity = $alert->getCompositeSeverityAttribute();
        $nextStep = $alert->getRecommendedNextStepAttribute();

        $this->assertNotSame('Escalation needed', $biggestRisk);
        $this->assertNotSame(ReviewRiskSeverity::HIGH, $severity);
        $this->assertNotSame(ReviewRiskSeverity::CRITICAL, $severity);
        // Mild review should get a reply action, not dismiss/monitor
        $this->assertStringContainsString('Reply', $nextStep, 'Mild review should suggest replying');
    }

    public function test_dismiss_monitor_action_cannot_have_high_or_critical_severity(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'This place is a complete scam and fraud.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'scam',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $severity = $alert->getCompositeSeverityAttribute();
        $nextStep = $alert->getRecommendedNextStepAttribute();

        $this->assertSame(ReviewRiskSeverity::HIGH, $severity);
        $this->assertStringNotContainsString('Dismiss', $nextStep);
        $this->assertStringNotContainsString('monitor', $nextStep);
        $this->assertStringNotContainsString('low urgency', $nextStep);
    }

    public function test_biggest_risk_and_next_step_do_not_contradict(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();

        $cases = [
            ['text' => 'The food was cold and the waiter was rude.', 'rating' => 2],
            ['text' => 'Scam operation, do not trust them.', 'rating' => 1],
            ['text' => 'Overbooked and turned away at the door.', 'rating' => 1],
            ['text' => '', 'rating' => 2],
            ['text' => 'Great view, service might be better.', 'rating' => 3],
        ];

        foreach ($cases as $i => $case) {
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => $case['rating'],
                'review_text' => $case['text'],
            ]);

            ReviewRiskAlert::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'category' => ReviewRiskCategory::LOW_RATING,
                'severity' => ReviewRiskSeverity::LOW,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]);

            $alert = $review->riskAlerts()->first();
            $nextStep = $alert->getRecommendedNextStepAttribute();
            $severity = $alert->getCompositeSeverityAttribute();
            $biggestRisk = $alert->getBiggestRiskAttribute();

            $this->assertNotNull($nextStep, "Case {$i}: next step should not be null");
            $this->assertNotNull($biggestRisk, "Case {$i}: biggest risk should not be null");

            // If severity is HIGH or CRITICAL, next step must not be dismiss/monitor
            if (in_array($severity, [ReviewRiskSeverity::HIGH, ReviewRiskSeverity::CRITICAL], true)) {
                $this->assertStringNotContainsString('Dismiss', $nextStep, "Case {$i}: HIGH/CRITICAL should not have Dismiss");
                $this->assertStringNotContainsString('monitor', $nextStep, "Case {$i}: HIGH/CRITICAL should not have monitor");
            }
        }
    }

    public function test_view_page_shows_biggest_risk_and_secondary_signals(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());

        $this->assertStringContainsString('Risk type', $resourceSource, 'View should show Risk type');
        $this->assertStringContainsString('All risk signals', $resourceSource, 'View should show secondary signals');
        $this->assertStringNotContainsString('Risk Type: Review Intelligence', $resourceSource, 'View should not show old generic labels');
    }

    public function test_no_row_has_high_or_critical_with_monitor_dismiss_low_urgency(): void
    {
        // This test validates the invariant: HIGH/CRITICAL severity must never
        // have a dismiss/monitor/low-urgency next step, regardless of alert composition.

        [$tenant, $user, $location] = $this->tenantContext();

        // Case: rating-only with a sibling HIGH alert — should cap severity
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 2, 'review_text' => '',
            'reviewed_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $severity = $alert->getCompositeSeverityAttribute();
        $nextStep = $alert->getRecommendedNextStepAttribute();

        // Rating-only with HIGH sibling should be capped
        $this->assertNotSame(ReviewRiskSeverity::HIGH, $severity, 'Rating-only should cap severity');
        $this->assertNotSame(ReviewRiskSeverity::CRITICAL, $severity);
        $this->assertStringNotContainsString('Dismiss', $nextStep);
        $this->assertStringNotContainsString('monitor', $nextStep);
        $this->assertStringContainsString('low urgency', $nextStep, 'Rating-only with capped MEDIUM severity can say low urgency');
    }

    public function test_low_urgency_biggest_risk_never_has_high_or_critical_severity(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();

        // Very short mild review
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 3, 'review_text' => 'not great',
            'reviewed_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $biggestRisk = $alert->getBiggestRiskAttribute();
        $severity = $alert->getCompositeSeverityAttribute();

        $this->assertTrue(
            in_array($biggestRisk, ['Low urgency', 'Low rating'], true),
            'Short mild review should be Low urgency or Low rating'
        );
        $this->assertNotSame(ReviewRiskSeverity::HIGH, $severity);
        $this->assertNotSame(ReviewRiskSeverity::CRITICAL, $severity);
    }

    public function test_empty_or_rating_only_never_maps_to_reputation_risk(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => '',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $biggestRisk = $alert->getBiggestRiskAttribute();

        $this->assertNotSame('Reputation risk', $biggestRisk, 'Rating-only should not be Reputation risk');
        $this->assertNotSame('Staff/service risk', $biggestRisk, 'Rating-only should not be Staff/service risk');
    }

    public function test_view_page_does_not_show_risk_type_review_intelligence(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        $this->assertStringNotContainsString('Risk Type', $infolistSource, 'View should not show old Risk Type label');
        $this->assertStringNotContainsString('Review Intelligence', $infolistSource);
        $this->assertStringNotContainsString('Escalate To Manager', $infolistSource);
        $this->assertStringNotContainsString('Safe Summary', $infolistSource);
        $this->assertStringNotContainsString('recommended_action', $infolistSource, 'View should not show raw recommended_action column');
        $this->assertStringNotContainsString('risk_score', $infolistSource, 'View should not show raw risk_score');
        $this->assertStringNotContainsString('matched_keyword', $infolistSource, 'View should not show raw matched_keyword');
    }

    public function test_view_page_shows_triage_fields(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        $this->assertStringContainsString('Risk type', $infolistSource);
        $this->assertStringContainsString('Risk signals', $infolistSource);
        $this->assertStringContainsString('getBiggestRiskAttribute', $infolistSource);
        $this->assertStringContainsString('getRiskSignalsAttribute', $infolistSource);
    }

    public function test_critical_high_rows_sort_before_medium_low(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();

        // Create alerts with different severities
        $lowReview = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 2, 'review_text' => 'Mild complaint.',
            'reviewed_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $lowReview->id, 'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $criticalReview = Review::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'rating' => 1, 'review_text' => 'Scam and fraud operation.',
            'reviewed_at' => now()->subHours(2),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'review_id' => $criticalReview->id, 'severity' => ReviewRiskSeverity::CRITICAL,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $this->assertCount(2, $records);
        // Critical should come before Low
        $this->assertSame(ReviewRiskSeverity::CRITICAL, $records->first()->severity);
    }

    public function test_scam_refund_maps_to_service_recovery_risk(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'This place overcharged my card and refused a refund.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $biggestRisk = $records->first()->getBiggestRiskAttribute();
        $this->assertSame('Service recovery risk', $biggestRisk, 'Refund/overcharge should map to Service recovery risk');
    }

    public function test_overbooking_maps_to_event_operations_risk(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'They overbooked the event and cancelled our reservation.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $biggestRisk = $records->first()->getBiggestRiskAttribute();
        $this->assertSame('Event operations risk', $biggestRisk);
    }

    public function test_rating_only_maps_to_low_rating_and_low_severity(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => '',
            'reviewed_at' => now()->subHour(),
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->assertSame('Low rating', $alert->getBiggestRiskAttribute());
        $this->assertSame(ReviewRiskSeverity::LOW, $alert->getCompositeSeverityAttribute());

        $signals = $alert->getRiskSignalsAttribute();
        $this->assertNotContains('Escalation needed', $signals, 'Rating-only should not be Escalation needed');
    }

    public function test_mild_short_complaint_not_escalation_needed(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Not great.',
            'reviewed_at' => now()->subHour(),
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $signals = $alert->getRiskSignalsAttribute();
        $this->assertNotContains('Escalation needed', $signals, 'Mild short review should not be Escalation needed');
    }

    public function test_recommended_next_step_is_specific_and_short(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'This place is a complete scam. They overcharged my card.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'scam',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();
        $row = $records->first();

        $nextStep = $row->getRecommendedNextStepAttribute();
        $this->assertStringContainsString('refund', strtolower($nextStep));
        $this->assertLessThan(60, mb_strlen($nextStep), 'Next step should be concise');
    }

    public function test_table_still_includes_required_columns(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Some risk text.',
            'reviewed_at' => now()->subHour(),
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertCanSeeTableRecords([$alert])
            ->assertSee('Review')
            ->assertSee('Triage summary')
            ->assertSee('Risk type')
            ->assertSee('Priority')
            ->assertSee('Status');
    }

    public function test_no_card_style_redesign_present(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());

        $this->assertStringNotContainsString('Card::make', $source);
        $this->assertStringNotContainsString('cards(', $source);
        $this->assertStringNotContainsString('dashboard', $source);
    }

    public function test_open_original_review_action_only_shows_when_safe_url_exists(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $reviewWithUrl = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Public review with URL.',
            'review_url' => 'https://www.google.com/maps/contrib/123/reviews',
        ]);
        $reviewWithoutUrl = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'No URL here.',
            'review_url' => null,
        ]);

        $alertWithUrl = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewWithUrl->id,
        ]);
        $alertWithoutUrl = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewWithoutUrl->id,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertTableActionVisible('openOriginalReview', $alertWithUrl)
            ->assertTableActionHidden('openOriginalReview', $alertWithoutUrl);
    }

    public function test_navigation_badge_counts_distinct_reviews_with_open_alerts(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        // Step 24A.1 — the count remains a product fact; navigation no longer
        // renders a competing attention badge.
        $this->assertSame(1, ReviewRiskAlertResource::openAlertReviewCount());
        $this->assertNull(ReviewRiskAlertResource::getNavigationBadge());
    }

    public function test_risk_alert_customer_view_excludes_provider_debug_and_raw_fields(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));
        $source = $resourceSource.$infolistSource;

        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
        $this->assertStringNotContainsString('DataForSEO', $source);
        $this->assertStringNotContainsString('OpenAI', $source);
        $this->assertStringNotContainsString('prompt_version', $source);
    }

    public function test_dismissed_alerts_do_not_appear_as_open_rows(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Dismissed review.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::DISMISSED,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $this->assertCount(0, $component->instance()->getTableRecords());
    }

    public function test_service_complaint_maps_to_staff_service_risk(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'The service is terrible, completely unprofessional behavior.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $this->assertSame('Staff/service risk', $alert->getBiggestRiskAttribute());
        $this->assertStringContainsString(
            'complaint',
            strtolower($alert->getRecommendedNextStepAttribute()),
        );
    }

    public function test_reserved_keyword_maps_to_event_operations_risk(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Waited over a hour never got our table that I reserved.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $this->assertSame('Event operations risk', $alert->getBiggestRiskAttribute());
        $this->assertStringContainsString(
            'reservation',
            strtolower($alert->getRecommendedNextStepAttribute()),
        );
    }

    public function test_reputation_risk_does_not_override_staff_keywords(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Terrible service. The waiter was extremely rude.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $this->assertSame('Staff/service risk', $alert->getBiggestRiskAttribute());
    }

    public function test_reputation_risk_does_not_override_reservation_keywords(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Made a reservation but they gave away our table.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $this->assertSame('Event operations risk', $alert->getBiggestRiskAttribute());
    }

    public function test_yolkis_maps_to_reputation_risk(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Yolkis Cabrera disaster. Social media pile-on about this place.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $alert = $review->riskAlerts()->first();
        $this->assertSame('Reputation risk', $alert->getBiggestRiskAttribute());
        $this->assertStringContainsString(
            'yolkis',
            strtolower($alert->getRecommendedNextStepAttribute()),
        );
    }

    public function test_label_and_action_never_mismatch_for_known_action_phrases(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();

        $cases = [
            [
                'text' => 'The staff ignored us for 20 minutes.',
                'expected_label' => 'Staff/service risk',
                'action_marker' => 'staff',
            ],
            [
                'text' => 'My reservation was not honored after driving an hour.',
                'expected_label' => 'Event operations risk',
                'action_marker' => 'reservation',
            ],
            [
                'text' => 'They charged me twice and refused to refund.',
                'expected_label' => 'Service recovery risk',
                'action_marker' => 'refund',
            ],
            [
                'text' => 'Yolkis is right. Social media will hear about this.',
                'expected_label' => 'Reputation risk',
                'action_marker' => 'yolkis',
            ],
            [
                'text' => 'Food was cold and the kitchen was slow.',
                'expected_label' => 'Food/service risk',
                'action_marker' => 'food',
            ],
        ];

        foreach ($cases as $i => $case) {
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 2,
                'review_text' => $case['text'],
            ]);

            ReviewRiskAlert::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'category' => ReviewRiskCategory::LOW_RATING,
                'severity' => ReviewRiskSeverity::MEDIUM,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]);

            $alert = $review->riskAlerts()->first();

            $this->assertSame(
                $case['expected_label'],
                $alert->getBiggestRiskAttribute(),
                "Case {$i}: label mismatch for '{$case['text']}'"
            );

            $this->assertStringContainsString(
                $case['action_marker'],
                strtolower($alert->getRecommendedNextStepAttribute()),
                "Case {$i}: action mismatch for '{$case['text']}'"
            );
        }
    }

    public function test_view_page_has_responsive_internal_columns(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        // Cards remain stacked but internal fields use responsive columns
        $this->assertStringNotContainsString('->columns(2)', $infolistSource);
        $this->assertStringNotContainsString('->columns(3)', $infolistSource);

        // Responsive column arrays should be used instead
        $this->assertStringContainsString("['md' => 2, 'xl' => 5]", $infolistSource);
        $this->assertStringContainsString("['md' => 2, 'xl' => 4]", $infolistSource);
        $this->assertStringContainsString("['md' => 3]", $infolistSource);
    }

    public function test_view_page_sections_appear_in_correct_order(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));
        $clean = preg_replace('/\/\/.*/', '', $infolistSource);

        $posCustomerReview = mb_strpos($clean, "Section::make(__('Customer Review')");
        $posSuggestedReply = mb_strpos($clean, "Section::make(__('Suggested Public Reply')");
        $posManagerBrief = mb_strpos($clean, "Section::make(__('Manager Brief')");
        $posActionPlan = mb_strpos($clean, "Section::make(__('Recommended Action Plan')");
        $posStatus = mb_strpos($clean, "Section::make(__('Status')");
        $posQuickActions = mb_strpos($clean, "Section::make(__('Quick Actions')");

        $this->assertNotFalse($posCustomerReview);
        $this->assertNotFalse($posSuggestedReply);
        $this->assertNotFalse($posManagerBrief);
        $this->assertNotFalse($posActionPlan);
        $this->assertNotFalse($posStatus);
        $this->assertNotFalse($posQuickActions);

        // Order: Customer Review -> Suggested Public Reply -> Manager Brief -> Action Plan -> Status -> Quick Actions
        $this->assertLessThan($posSuggestedReply, $posCustomerReview);
        $this->assertLessThan($posManagerBrief, $posSuggestedReply);
        $this->assertLessThan($posActionPlan, $posManagerBrief);
        $this->assertLessThan($posStatus, $posActionPlan);
        $this->assertLessThan($posQuickActions, $posStatus);
    }

    public function test_view_page_header_has_no_business_actions(): void
    {
        $viewPageSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Pages/ViewReviewRiskAlert.php'));

        $this->assertStringContainsString('return []', $viewPageSource);
        $this->assertStringNotContainsString("label(__('Open original review')", $viewPageSource);
        $this->assertStringNotContainsString("label(__('Mark resolved')", $viewPageSource);
        $this->assertStringNotContainsString("label(__('Dismiss')", $viewPageSource);
        $this->assertStringNotContainsString("label(__('Copy reply guidance')", $viewPageSource);
    }

    public function test_view_page_has_quick_actions_section(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        $this->assertStringContainsString("Section::make(__('Quick Actions')", $infolistSource);
        $this->assertStringContainsString('ViewEntry', $infolistSource);
        $this->assertStringContainsString('quick-actions', $infolistSource);
    }

    public function test_quick_actions_blade_view_exists(): void
    {
        $viewPath = resource_path('views/filament/dashboard/resources/review-risk-alerts/quick-actions.blade.php');
        $this->assertFileExists($viewPath);

        $viewSource = file_get_contents($viewPath);
        $this->assertStringContainsString('wire:click="markResolved"', $viewSource);
        $this->assertStringContainsString('wire:click="dismiss"', $viewSource);
        $this->assertStringContainsString('navigator.clipboard.writeText', $viewSource);
        $this->assertStringContainsString('Open original review', $viewSource);
    }

    public function test_suggested_public_reply_is_before_quick_actions(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));
        $clean = preg_replace('/\/\/.*/', '', $infolistSource);
        $posSuggestedReply = mb_strpos($clean, "Section::make(__('Suggested Public Reply')");
        $posQuickActions = mb_strpos($clean, "Section::make(__('Quick Actions')");

        $this->assertNotFalse($posSuggestedReply);
        $this->assertNotFalse($posQuickActions);
        $this->assertLessThan($posQuickActions, $posSuggestedReply);
    }

    public function test_rating_and_review_text_visible_in_infolist(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        $this->assertStringContainsString("label(__('Rating')", $infolistSource);
        $this->assertStringContainsString("label(__('Review text')", $infolistSource);
        $this->assertStringContainsString('rating_max', $infolistSource);
    }

    public function test_mark_resolved_and_dismiss_are_local_actions_only(): void
    {
        $viewPageSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Pages/ViewReviewRiskAlert.php'));

        $this->assertStringContainsString('public function markResolved', $viewPageSource);
        $this->assertStringContainsString('public function dismiss', $viewPageSource);
        $this->assertStringNotContainsString('Http', $viewPageSource);
        $this->assertStringNotContainsString('Google', $viewPageSource);
    }

    public function test_default_infolist_is_single_column(): void
    {
        $viewPageSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Pages/ViewReviewRiskAlert.php'));

        $this->assertStringContainsString('->columns(1)', $viewPageSource);
    }

    public function test_model_has_copy_reply_label_accessor(): void
    {
        $modelSource = file_get_contents(app_path('Models/ReviewRiskAlert.php'));

        $this->assertStringContainsString('getCopyReplyLabelAttribute', $modelSource);
        $this->assertStringContainsString('getCopyReplyTextAttribute', $modelSource);
        $this->assertStringContainsString('getCopyActionPlanTextAttribute', $modelSource);
    }

    public function test_suggested_public_reply_has_inline_copy_button(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        $this->assertStringContainsString('inline_copy_reply', $infolistSource, 'Suggested Reply must have inline copy button entry');
        $this->assertStringContainsString('inline-copy-reply', $infolistSource, 'Inline copy button must reference blade view');

        $inlineViewPath = resource_path('views/filament/dashboard/resources/review-risk-alerts/inline-copy-reply.blade.php');
        $this->assertFileExists($inlineViewPath, 'Inline copy reply blade view must exist');

        $viewSource = file_get_contents($inlineViewPath);
        $this->assertStringContainsString('navigator.clipboard.writeText', $viewSource, 'Inline button must copy to clipboard');
        $this->assertStringContainsString('$copyText', $viewSource);
        $this->assertStringContainsString('$copyLabel', $viewSource);
        $this->assertStringContainsString('$reviewsUrl', $viewSource,
            'Inline copy reply view must support reviewsUrl for secondary link');
        $this->assertStringContainsString('Reviews & A.I. Replies', $viewSource,
            'Inline section should show Reviews & A.I. Replies link');
    }

    public function test_inline_copy_reply_view_receives_reviews_url_from_infolist(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        // The inline_copy_reply ViewEntry must pass reviewsUrl to the blade view
        $this->assertStringContainsString("'reviewsUrl'", $infolistSource,
            'Infolist must pass reviewsUrl to inline copy reply view');
    }

    public function test_suggested_public_reply_is_after_customer_review(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));
        $clean = preg_replace('/\/\/.*/', '', $infolistSource);

        $posCustomerReview = mb_strpos($clean, "Section::make(__('Customer Review')");
        $posSuggestedReply = mb_strpos($clean, "Section::make(__('Suggested Public Reply')");

        $this->assertNotFalse($posCustomerReview);
        $this->assertNotFalse($posSuggestedReply);
        $this->assertLessThan($posSuggestedReply, $posCustomerReview, 'Suggested Public Reply must come right after Customer Review');
    }

    public function test_suggested_reply_label_dynamic(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        // Card label is always "Suggested public reply" — the content changes based on availability
        $this->assertStringContainsString('Suggested public reply', $infolistSource);
        $this->assertStringNotContainsString('Reply guidance', $infolistSource,
            'Suggested Public Reply card must not show "Reply guidance" label');

        // Empty state view is used when no real suggested reply exists
        $this->assertStringContainsString('empty_suggested_reply', $infolistSource,
            'Empty state view entry must exist for missing suggested reply');

        // Copy button still uses the copy-specific accessors
        $this->assertStringContainsString('getCopyReplyLabelAttribute', $infolistSource);
    }

    public function test_suggested_reply_uses_real_draft_text(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        // Should use the real suggested reply from ReviewReplyDraft, not risk triage guidance
        $this->assertStringContainsString('getSuggestedReplyDisplayAttribute', $infolistSource);
        $this->assertStringNotContainsString('getPublicReplyGuidanceAttribute', $infolistSource,
            'Suggested reply card should not directly use risk triage guidance');
    }

    public function test_existing_public_reply_uses_safe_line_breaks(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        $this->assertStringContainsString('safeLineBreaks', $infolistSource,
            'Existing public reply must use safeLineBreaks to handle <br> tags');
        $this->assertStringContainsString('html_entity_decode', $infolistSource,
            'safeLineBreaks must decode HTML entities');
        $this->assertStringContainsString('strip_tags', $infolistSource,
            'safeLineBreaks must strip HTML tags');
    }

    public function test_safe_line_breaks_handles_encoded_entities(): void
    {
        // Simulate what safeLineBreaks does with encoded HTML
        $input = 'Dear Kelly,&lt;br&gt;I truly apologize... year&#039;s celebration. &lt;br&gt;Sincerely,&lt;br&gt;Management';
        $result = ReviewRiskAlertInfolist::safeLineBreaks($input);

        $this->assertStringContainsString('Kelly,<br', $result, 'Should decode &lt;br&gt; to line breaks');
        $this->assertStringNotContainsString('&lt;br&gt;', $result, 'Should not contain raw &lt;br&gt;');
        $this->assertStringNotContainsString('&amp;lt;br', $result, 'Should not contain double-encoded br');
        // &#039; is decoded by html_entity_decode, then e() re-escapes it;
        // the browser renders &#039; as a visible apostrophe. This is safe.
        $this->assertStringContainsString('&#039;', $result, 'Apostrophe should be HTML-escaped in output');
    }

    public function test_safe_line_breaks_strips_unsafe_html(): void
    {
        $input = 'Hello<br>World<script>alert("xss")</script>';
        $result = ReviewRiskAlertInfolist::safeLineBreaks($input);

        $this->assertStringNotContainsString('<script>', $result, 'Should strip unsafe HTML tags');
        $this->assertStringNotContainsString('</script>', $result, 'Should strip closing script tags');
        // strip_tags removes tags but leaves text content; that content is safe after e()
        $this->assertStringContainsString('&quot;xss&quot;', $result, 'Script content should be HTML-escaped');
    }

    public function test_owner_action_is_not_generic_when_ai_specific_exists(): void
    {
        $modelSource = file_get_contents(app_path('Models/ReviewRiskAlert.php'));

        // The default case should return the raw action text, not collapse to next_step
        $this->assertStringContainsString('default => $action', $modelSource,
            'Owner action should return raw AI text when not an enum value');
        $this->assertStringNotContainsString('default => $this->getRecommendedNextStepAttribute()', $modelSource,
            'Owner action should not fall back to recommended next step for unknown values');
    }

    public function test_map_owner_action_verb_keeps_specific_text(): void
    {
        $serviceSource = file_get_contents(app_path('Services/Greplio/ReviewRiskTriageService.php'));

        // Should keep AI-specific text, not collapse to investigate_with_manager
        $this->assertStringContainsString('return $trimmed', $serviceSource,
            'mapOwnerActionVerb should return specific AI text');
        $this->assertStringNotContainsString("return 'investigate_with_manager';", $serviceSource,
            'mapOwnerActionVerb should not collapse to generic investigate_with_manager');
    }

    public function test_model_accessors_use_review_resource(): void
    {
        $modelSource = file_get_contents(app_path('Models/ReviewRiskAlert.php'));

        $this->assertStringContainsString('ReviewResource::hasSuggestedReply', $modelSource);
        $this->assertStringContainsString('ReviewResource::suggestedReplyText', $modelSource);
        $this->assertStringNotContainsString("->replyDrafts()->where('status', 'pending_review')", $modelSource);
        $this->assertStringNotContainsString("getAttribute('content')", $modelSource);
        $this->assertStringNotContainsString("getAttribute('reply_text')", $modelSource);
        $this->assertStringNotContainsString("getAttribute('body')", $modelSource);
    }

    public function test_suggested_reply_empty_state_blade_view_exists(): void
    {
        $emptyViewPath = resource_path('views/filament/dashboard/resources/review-risk-alerts/empty-suggested-reply.blade.php');
        $this->assertFileExists($emptyViewPath, 'Empty state blade view for missing suggested reply must exist');

        $viewSource = file_get_contents($emptyViewPath);
        $this->assertStringContainsString('No Greplio suggested reply', $viewSource,
            'Empty state must explain that no suggested reply is available');
        $this->assertStringContainsString('Open Reviews & A.I. Replies', $viewSource,
            'Empty state must link to Reviews & A.I. Replies page');
    }

    public function test_copy_reply_accessors_return_empty_when_no_real_suggested_reply(): void
    {
        $modelSource = file_get_contents(app_path('Models/ReviewRiskAlert.php'));

        // The copy reply label and text must NOT contain "Copy reply guidance" or triage guidance
        $this->assertStringNotContainsString('Copy reply guidance', $modelSource,
            'getCopyReplyLabelAttribute must not return "Copy reply guidance"');

        // The model must still delegate to ReviewResource for real suggested reply
        $this->assertStringContainsString('ReviewResource::hasSuggestedReply', $modelSource,
            'Model must use ReviewResource::hasSuggestedReply');
        $this->assertStringContainsString('ReviewResource::suggestedReplyText', $modelSource,
            'Model must use ReviewResource::suggestedReplyText');
    }

    public function test_quick_actions_conditionally_shows_copy_suggested_reply(): void
    {
        $quickActionsSource = file_get_contents(resource_path('views/filament/dashboard/resources/review-risk-alerts/quick-actions.blade.php'));

        // The copy reply button must be wrapped in @if($copyReplyText)
        $this->assertStringContainsString('@if($copyReplyText)', $quickActionsSource,
            'Quick actions must conditionally show copy reply button');

        // Must still contain the copy button markup (inside the @if)
        $this->assertStringContainsString('navigator.clipboard.writeText', $quickActionsSource,
            'Quick actions must have clipboard copy functionality');
    }

    public function test_infolist_empty_state_is_only_visible_when_no_real_suggested_reply(): void
    {
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));

        // Empty state entry must be visible only when no real suggested reply exists
        $this->assertStringContainsString('! $record->getHasSuggestedReplyAttribute()', $infolistSource,
            'Empty state must be visible only when no real suggested reply exists');

        // The reply display TextEntry must be visible only when real suggested reply exists
        $this->assertStringContainsString('$record->getHasSuggestedReplyAttribute()', $infolistSource,
            'Reply TextEntry must be visible only when real suggested reply exists');
    }

    private function tenantContext(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'North Clinic',
            'city' => 'Chicago',
            'postal_code' => '60601',
        ]);

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        return [$tenant, $user, $location];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
