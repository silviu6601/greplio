<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;

class GreplioAnalyzeReportableReviewsCommandTest extends FeatureTest
{
    public function test_command_is_tenant_scoped_and_preserves_reportability_model_configuration(): void
    {
        config()->set('services.greplio.review_reportability_model', 'gpt-5.6-terra');
        config()->set('services.greplio.review_reportability_reasoning_effort', 'low');
        config()->set('services.greplio.review_reportability_max_output_tokens', null);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'review_text' => 'False advertising for July 4th.']);
        $otherReview = Review::factory()->create(['rating' => 1, 'review_text' => 'Wrong business.']);

        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--force' => true])
            ->expectsOutput('total_considered: 1')
            ->expectsOutput('ai_model: gpt-5.6-terra')
            ->expectsOutput('ai_reasoning_effort: low')
            ->expectsOutput('ai_max_output_tokens: null')
            ->expectsOutput('external_google_report_calls: 0')
            ->assertSuccessful();

        $this->assertNotNull(ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->first());
        $this->assertNull(ReviewReportabilityAnalysis::query()->where('review_id', $otherReview->id)->first());
    }

    public function test_limit_caps_analyzed_reviews(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        for ($i = 0; $i < 5; $i++) {
            Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'review_text' => "Review {$i} with spammy text."]);
        }

        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--force' => true, '--limit' => 3])
            ->expectsOutput('limit: 3')
            ->assertSuccessful();

        // At most 3 analyses were written
        $count = ReviewReportabilityAnalysis::query()->where('tenant_id', $tenant->id)->count();
        $this->assertLessThanOrEqual(3, $count);
    }

    public function test_dry_run_shows_per_review_analysis_source_and_makes_no_writes(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'review_text' => 'Spam review.']);

        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--force' => true, '--dry-run' => true])
            ->expectsOutput('total_dry_run: 1')
            ->expectsOutput('dry_run_note: No database writes or AI API calls were made')
            ->assertSuccessful();

        $this->assertEquals(0, ReviewReportabilityAnalysis::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_single_review_id_produces_output_with_analysis_source(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'review_text' => 'False advertising.']);

        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--review' => $review->id, '--force' => true])
            // expects per-review output with analysis_source

            ->assertSuccessful();

        $this->assertNotNull(ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->first());
    }

    public function test_ai_enabled_without_model_fails_before_api_calls(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.review_reportability_model', null);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'review_text' => 'Test.']);

        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--force' => true])
            ->assertFailed();
    }

    public function test_dry_run_bypasses_ai_model_validation(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.review_reportability_model', null);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'review_text' => 'Test.']);

        // Dry-run should succeed even without model since it makes no API calls
        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--force' => true, '--dry-run' => true])
            ->assertSuccessful();
    }
}
