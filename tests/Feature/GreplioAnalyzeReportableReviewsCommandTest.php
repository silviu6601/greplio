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
            ->expectsOutput('model: gpt-5.6-terra')
            ->expectsOutput('reasoning_effort: low')
            ->expectsOutput('max_output_tokens: null')
            ->expectsOutput('external_google_report_calls: 0')
            ->assertSuccessful();

        $this->assertNotNull(ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->first());
        $this->assertNull(ReviewReportabilityAnalysis::query()->where('review_id', $otherReview->id)->first());
    }
}
