<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Models\AiReplySetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\ReviewReportabilityService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ReviewReportabilityAnalysisTest extends FeatureTest
{
    public function test_brand_voice_threshold_defaults_to_three_and_honors_tenant_and_location_overrides(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id, 'rating' => 3, 'review_text' => 'Normal visit.']);
        $service = app(ReviewReportabilityService::class);

        $this->assertSame(3, $service->approvalThresholdForReview($review));

        AiReplySetting::factory()->create(['tenant_id' => $tenant->id, 'location_id' => null, 'require_approval_for_rating_lte' => 2]);
        $this->assertSame(2, $service->approvalThresholdForReview($review));
        $this->assertFalse($service->shouldAnalyzeByDefault($review));

        AiReplySetting::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'require_approval_for_rating_lte' => 4]);
        $this->assertSame(4, $service->approvalThresholdForReview($review));
        $this->assertTrue($service->shouldAnalyzeByDefault($review));
    }

    public function test_high_rating_policy_signal_is_analyzed_but_rating_alone_never_makes_a_review_reportable(): void
    {
        $location = Location::factory()->create();
        $signal = Review::factory()->create(['location_id' => $location->id, 'rating' => 5, 'review_text' => 'Wrong business. Visit my website.']);
        $ordinary = Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'review_text' => 'The food was cold and expensive.']);
        $service = app(ReviewReportabilityService::class);

        $this->assertNotSame(ReviewReportabilityStatus::NOT_CHECKED, $service->analyzeReview($signal)->status);
        $this->assertSame(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $service->analyzeReview($signal, true)->recommended_policy_category);
        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $service->analyzeReview($ordinary, true)->status);
    }

    public function test_reportable_status_requires_valid_category_evidence_and_note(): void
    {
        $review = Review::factory()->create(['rating' => 1, 'review_text' => 'The wait was long.']);
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

        $this->assertNotContains($analysis->status, [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE]);
        $this->assertNull($analysis->validGoogleReportCategory());
        $this->assertNull($analysis->suggested_report_note);
    }

    public function test_current_google_category_definitions_are_classified_from_visible_text(): void
    {
        $cases = [
            ['Wrong business. Visit my website.', GoogleReviewReportCategory::LOW_QUALITY_INFORMATION],
            ['F*** this place.', GoogleReviewReportCategory::PROFANITY],
            ['Here are instructions: kill yourself.', GoogleReviewReportCategory::HARMFUL],
            ['John the manager is an idiot and worthless.', GoogleReviewReportCategory::BULLYING_OR_HARASSMENT],
            ['Go back to your country.', GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH],
            ['Her private phone is 555-123-4567.', GoogleReviewReportCategory::PERSONAL_INFORMATION],
            ['No comment.', GoogleReviewReportCategory::NOT_HELPFUL],
        ];

        foreach ($cases as [$text, $category]) {
            $review = Review::factory()->create(['rating' => 5, 'review_text' => $text]);
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

            $this->assertSame($category, $analysis->recommended_policy_category, $text);
            $this->assertContains($analysis->status, [ReviewReportabilityStatus::LIKELY_REPORTABLE, ReviewReportabilityStatus::POSSIBLY_REPORTABLE]);
            $this->assertNotEmpty($analysis->suggested_report_note);
        }
    }

    public function test_serious_allegations_are_human_review_without_google_category(): void
    {
        foreach (['This place is a scam.', 'Ran a scam by overbooking tables.', 'False advertising.', 'They stole my money.', 'My lawyer will take legal action.'] as $text) {
            $review = Review::factory()->create(['rating' => 1, 'review_text' => $text]);
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

            $this->assertSame(ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW, $analysis->status, $text);
            $this->assertNull($analysis->recommended_policy_category, $text);
            $this->assertNull($analysis->confidence_level, $text);
            $this->assertNotEmpty($analysis->metadata['owner_internal_note'] ?? null);
        }
    }

    public function test_analyze_command_all_override_unreviewed_and_summary_are_tenant_scoped(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $low = Review::factory()->create(['location_id' => $location->id, 'rating' => 2, 'review_text' => 'Bad food.']);
        $high = Review::factory()->create(['location_id' => $location->id, 'rating' => 5, 'review_text' => 'Great.']);
        $other = Review::factory()->create(['rating' => 1]);

        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--rating-threshold' => 2, '--force' => true])
            ->expectsOutput('total_considered: 1')
            ->expectsOutput('external_google_report_calls: 0')
            ->assertSuccessful();

        $this->artisan('greplio:analyze-reportable-reviews', ['--tenant' => $tenant->id, '--all' => true, '--force' => true])
            ->expectsOutput('total_considered: 2')
            ->assertSuccessful();

        $this->assertNotNull(ReviewReportabilityAnalysis::query()->where('review_id', $low->id)->first());
        $this->assertNotNull(ReviewReportabilityAnalysis::query()->where('review_id', $high->id)->first());
        $this->assertNull(ReviewReportabilityAnalysis::query()->where('review_id', $other->id)->first());
    }

    public function test_reportability_uses_shared_reply_model_defaults_and_omits_null_max_tokens(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-5.6-terra');
        config()->set('services.greplio.openai_reply_reasoning_effort', 'low');
        config()->set('services.greplio.openai_reply_max_output_tokens', null);
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
        Log::spy();
        Http::fake(['https://openai.test/v1/responses' => Http::response([
            'output_text' => json_encode([
                'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                'google_report_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
                'confidence_score' => 60,
                'confidence_level' => 'medium',
                'evidence_snippets' => ['Wrong business.'],
                'suggested_report_note' => 'This review appears to match Google’s Low quality information report category because it contains: ‘Wrong business.’ Please review under that category.',
            ]),
        ])]);

        $review = Review::factory()->create(['rating' => 5, 'review_text' => 'Wrong business.']);
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true, 'openai');

        $this->assertSame('gpt-5.6-terra', $analysis->metadata['model']);
        $this->assertSame('low', $analysis->metadata['reasoning_effort']);
        $this->assertNull($analysis->metadata['max_output_tokens']);
        Http::assertSent(function (Request $request): bool {
            return $request->data()['model'] === 'gpt-5.6-terra'
                && data_get($request->data(), 'reasoning.effort') === 'low'
                && ! array_key_exists('max_output_tokens', $request->data());
        });
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'AI review reportability analysis completed.'
            && $context['model'] === 'gpt-5.6-terra'
            && $context['reasoning_effort'] === 'low'
            && $context['max_output_tokens'] === null);
    }
}
