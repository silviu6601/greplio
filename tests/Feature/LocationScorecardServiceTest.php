<?php

namespace Tests\Feature;

use App\Constants\LocationScoreRiskLevel;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\LocationScorecardService;
use Illuminate\Support\Facades\DB;

class LocationScorecardServiceTest extends FeatureTest
{
    public function test_high_performing_location_gets_high_score(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
        ]);

        Review::factory()
            ->count(10)
            ->create([
                'location_id' => $location->id,
                'rating' => 5,
                'is_answered' => true,
                'is_risky' => false,
            ]);

        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($location);

        $this->assertGreaterThanOrEqual(90, $scorecard['score']);
        $this->assertSame(LocationScoreRiskLevel::LOW, $scorecard['risk_level']);
        $this->assertSame(5.0, $scorecard['metrics']['average_rating']);
        $this->assertSame(10, $scorecard['metrics']['review_volume']);
    }

    public function test_risky_unanswered_location_gets_lower_score(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
        ]);

        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
        ]);

        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($location);

        $this->assertLessThan(50, $scorecard['score']);
        $this->assertSame(LocationScoreRiskLevel::HIGH, $scorecard['risk_level']);
        $this->assertSame(1, $scorecard['metrics']['unanswered_reviews']);
        $this->assertSame(1, $scorecard['metrics']['risky_reviews']);
        $this->assertSame(1, $scorecard['metrics']['open_risk_alerts']);
        $this->assertSame(1, $scorecard['metrics']['reply_drafts_needing_approval']);
    }

    public function test_scorecard_metrics_are_tenant_isolated(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        Review::factory()->create([
            'location_id' => $locationA->id,
            'rating' => 5,
            'is_answered' => true,
            'is_risky' => false,
        ]);

        $tenantBReview = Review::factory()->create([
            'location_id' => $locationB->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $tenantBReview->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($locationA);

        $this->assertSame(1, $scorecard['metrics']['review_volume']);
        $this->assertSame(0, $scorecard['metrics']['unanswered_reviews']);
        $this->assertSame(0, $scorecard['metrics']['risky_reviews']);
        $this->assertSame(0, $scorecard['metrics']['open_risk_alerts']);
    }

    public function test_recommended_actions_are_generated(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'is_answered' => false,
            'is_risky' => true,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($location);

        $this->assertContains('Reply to unanswered reviews.', $scorecard['recommended_actions']);
        $this->assertContains('Triage risky reviews and resolve open risk alerts.', $scorecard['recommended_actions']);
        $this->assertContains('Approve or revise reply drafts waiting for approval.', $scorecard['recommended_actions']);
    }

    public function test_scorecard_is_memoized_per_service_instance(): void
    {
        $location = Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
        ]);

        Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 5,
            'is_answered' => true,
        ]);

        $service = app(LocationScorecardService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service->scorecardForLocation($location);
        $queriesAfterFirstCall = count(DB::getQueryLog());

        $service->scorecardForLocation($location);
        $queriesAfterSecondCall = count(DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertGreaterThan(0, $queriesAfterFirstCall);
        $this->assertSame($queriesAfterFirstCall, $queriesAfterSecondCall);
    }
}
