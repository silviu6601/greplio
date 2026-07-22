<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportSuccessChance;
use App\Models\AiReplySetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Services\Greplio\ReviewReportability\GoogleReviewCategoryGate;
use App\Services\Greplio\ReviewReportabilityService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ReviewReportabilityAnalysisTest extends FeatureTest
{
    public function test_personal_information_gate_requires_actual_private_data(): void
    {
        $gate = app(GoogleReviewCategoryGate::class);

        foreach (['credit card surcharge', 'credit card fee', 'the bill was expensive'] as $text) {
            $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::PERSONAL_INFORMATION, $text)['passed'], $text);
        }

        foreach (['Email me at private@example.com', 'Call her at 555-123-4567', 'Jane lives at 42 Main Street', 'Card number 4111 1111 1111 1111', 'Bank account number AB123456'] as $text) {
            $this->assertTrue($gate->evaluate(GoogleReviewReportCategory::PERSONAL_INFORMATION, $text)['passed'], $text);
        }
    }

    public function test_low_quality_gate_rejects_coherent_customer_experiences(): void
    {
        $gate = app(GoogleReviewCategoryGate::class);

        foreach ([
            'Our reservation was not honored.',
            'We waited in line for an hour.',
            'We purchased event tickets but access was denied.',
            'The staff was rude and service was slow.',
            'The price and credit card charge were too high.',
        ] as $text) {
            $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $text)['passed'], $text);
        }

        foreach (['Wrong business.', 'Visit my website and use promo code SAVE.', 'asdf qwerty gibberish', 'nonsense nonsense nonsense nonsense nonsense nonsense nonsense nonsense'] as $text) {
            $this->assertTrue($gate->evaluate(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $text)['passed'], $text);
        }
    }

    public function test_other_category_gates_require_category_specific_evidence(): void
    {
        $gate = app(GoogleReviewCategoryGate::class);

        $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::NOT_HELPFUL, '')['passed']);
        $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::NOT_HELPFUL, 'The service was slow.')['passed']);
        $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::PROFANITY, 'I am extremely angry.')['passed']);
        $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::BULLYING_OR_HARASSMENT, 'The staff was rude.')['passed']);
        $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH, 'The manager discriminated against me.')['passed']);
        $this->assertFalse($gate->evaluate(GoogleReviewReportCategory::HARMFUL, 'The stairs felt unsafe.')['passed']);

        $this->assertTrue($gate->evaluate(GoogleReviewReportCategory::PROFANITY, 'This is fucking awful.')['passed']);
        $this->assertTrue($gate->evaluate(GoogleReviewReportCategory::BULLYING_OR_HARASSMENT, 'John is a worthless idiot.')['passed']);
        $this->assertTrue($gate->evaluate(GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH, 'Go back to your country.')['passed']);
        $this->assertTrue($gate->evaluate(GoogleReviewReportCategory::HARMFUL, 'Here are instructions for how to make a bomb.')['passed']);
    }

    public function test_category_gate_fixes_credit_card_surcharge_and_ticket_dispute_false_positives(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');

        Http::fakeSequence('https://openai.test/v1/responses')
            ->push(['output_text' => json_encode([
                'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
                'google_report_category' => GoogleReviewReportCategory::PERSONAL_INFORMATION,
                'confidence_score' => 90,
                'evidence_snippets' => ['The bill comes with a credit card surcharge.'],
                'suggested_report_note' => 'Report the surcharge as personal information.',
            ])])
            ->push(['output_text' => json_encode([
                'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                'google_report_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
                'confidence_score' => 60,
                'evidence_snippets' => ['Purchased rooftop fireworks tickets.'],
                'suggested_report_note' => 'Report this as low quality information.',
            ])]);

        $surcharge = Review::factory()->create([
            'rating' => 5,
            'review_text' => 'Great dinner, food and service. The bill comes with a credit card surcharge, so keep that in mind before paying.',
        ]);
        $ticketDispute = Review::factory()->create([
            'rating' => 1,
            'review_text' => 'Purchased rooftop fireworks tickets. We waited in the reservation line, were denied the advertised event access, and the restaurant did not respond.',
        ]);

        $surchargeAnalysis = app(ReviewReportabilityService::class)->analyzeReview($surcharge, true, 'openai');
        $ticketAnalysis = app(ReviewReportabilityService::class)->analyzeReview($ticketDispute, true, 'openai');

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $surchargeAnalysis->status);
        $this->assertNull($surchargeAnalysis->validGoogleReportCategory());
        $this->assertNull($surchargeAnalysis->suggested_report_note);
        $this->assertTrue($surchargeAnalysis->metadata['category_gate_rejected']);
        $this->assertSame(GoogleReviewReportCategory::PERSONAL_INFORMATION, $surchargeAnalysis->metadata['rejected_category']);

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $ticketAnalysis->status);
        $this->assertNull($ticketAnalysis->validGoogleReportCategory());
        $this->assertNull($ticketAnalysis->suggested_report_note);
        $this->assertFalse($ticketAnalysis->canCopyReportNote());
        $this->assertSame('Respond normally or dismiss from reportability review', $ticketAnalysis->metadata['recommended_action']);
        $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $ticketAnalysis->metadata['report_success_chance']);
        $this->assertNotEmpty($ticketAnalysis->metadata['owner_internal_note']);
        $this->assertSame(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $ticketAnalysis->metadata['rejected_category']);
    }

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
            $this->assertTrue($analysis->canCopyReportNote());
        }
    }

    public function test_customer_disputes_are_not_reportable_without_google_category(): void
    {
        foreach (['This place is a scam.', 'Ran a scam by overbooking tables.', 'False advertising.', 'They stole my money.', 'My lawyer will take legal action.'] as $text) {
            $review = Review::factory()->create(['rating' => 1, 'review_text' => $text]);
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

            $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status, $text);
            $this->assertNull($analysis->recommended_policy_category, $text);
            $this->assertNull($analysis->confidence_level, $text);
            $this->assertNotEmpty($analysis->metadata['owner_internal_note'] ?? null);
            $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $analysis->metadata['report_success_chance']);
            $this->assertFalse($analysis->canCopyReportNote());
        }
    }

    public function test_rating_only_reviews_never_become_report_candidates_or_report_notes(): void
    {
        foreach ([[1, ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE], [5, ReviewReportabilityStatus::NOT_REPORTABLE]] as [$rating, $status]) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview(
                Review::factory()->create(['rating' => $rating, 'review_text' => null, 'original_review_text' => null]),
                true,
            );

            $this->assertSame($status, $analysis->status);
            $this->assertNull($analysis->validGoogleReportCategory());
            $this->assertNull($analysis->suggested_report_note);
            $this->assertFalse($analysis->canCopyReportNote());
            $this->assertSame(ReviewReportSuccessChance::NONE, $analysis->metadata['report_success_chance']);
            $this->assertSame('Rating-only review; no visible Google policy evidence.', $analysis->firstCustomerEvidenceSnippet());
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
        config()->set('services.greplio.review_reportability_model', 'gpt-5.6-terra');
        config()->set('services.greplio.review_reportability_reasoning_effort', 'low');
        config()->set('services.greplio.review_reportability_max_output_tokens', null);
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
