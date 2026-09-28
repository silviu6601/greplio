<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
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

        /*
         * Step 45B — a gate-rejected AI suggestion is neutralised (category and
         * report note cleared) but surfaced to a human instead of being silently
         * marked "not reportable": the owner decides.
         */
        $this->assertSame(ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW, $surchargeAnalysis->status);
        $this->assertNull($surchargeAnalysis->validGoogleReportCategory());
        $this->assertNull($surchargeAnalysis->suggested_report_note);
        $this->assertFalse($surchargeAnalysis->canCopyReportNote());
        $this->assertTrue($surchargeAnalysis->metadata['category_gate_rejected']);
        $this->assertSame(GoogleReviewReportCategory::PERSONAL_INFORMATION, $surchargeAnalysis->metadata['rejected_category']);

        // A direct customer dispute with no policy category is not reportable.
        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $ticketAnalysis->status);
        $this->assertNull($ticketAnalysis->validGoogleReportCategory());
        $this->assertNull($ticketAnalysis->suggested_report_note);
        $this->assertFalse($ticketAnalysis->canCopyReportNote());
        $this->assertSame('Respond normally or dismiss from reportability review', $ticketAnalysis->metadata['recommended_action']);
        $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $ticketAnalysis->metadata['report_success_chance']);
        $this->assertNotEmpty($ticketAnalysis->metadata['owner_internal_note']);
        $this->assertNotEmpty($ticketAnalysis->metadata['reportability_guardrail_reason']);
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
            // The customer never sees "None"; a rating-only review floors at the
            // honest Very low tier.
            $this->assertSame(ReviewReportSuccessChance::VERY_LOW, $analysis->metadata['report_success_chance']);
            $this->assertSame('Rating-only review; no visible text showing a Google policy violation.', $analysis->firstCustomerEvidenceSnippet());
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

        $this->assertSame('gpt-5.6-terra', $analysis->metadata['ai_model']);
        $this->assertSame('low', $analysis->metadata['ai_reasoning_effort']);
        $this->assertNull($analysis->metadata['ai_max_output_tokens']);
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

    // ── Redesigned owner-facing accessor tests ──────────────────────────

    public function test_rating_only_review_returns_monitor_and_no_category(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => null,
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
            'confidence_score' => 0,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('Monitor', $analysis->reportRecommendationLabel());
        $this->assertSame('No clear policy category', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('Very unlikely', $analysis->successEstimateLabel());
        $this->assertSame('none', $analysis->reportRecommendationTone());
        $this->assertStringContainsString('No written text to evaluate', $analysis->ownerExplanation());
        $this->assertSame('Insufficient evidence', $analysis->strictPolicyVerdictLabel());
    }

    public function test_normal_food_service_complaint_returns_reply_publicly(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'The food was cold, the service was terrible, and I will never come back.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 2,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 15,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('Reply publicly', $analysis->reportRecommendationLabel());
        $this->assertSame('No clear policy category', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('Very unlikely', $analysis->successEstimateLabel());
        $this->assertStringContainsString('customer experience complaint', $analysis->ownerExplanation());
    }

    public function test_viral_pile_on_returns_try_reporting_with_low_quality_category(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Yolkis Cabrera was right. Everyone is talking about this place on social media and it is awful.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 15,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [
                'category_gate_rejected' => false,
                'category_gate_passed' => false,
            ],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('Try reporting', $analysis->reportRecommendationLabel());
        $this->assertStringContainsString('Low quality information', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('Unlikely', $analysis->successEstimateLabel());
        $this->assertSame('possible', $analysis->reportRecommendationTone());
        $this->assertStringContainsString('social-media', strtolower($analysis->ownerExplanation()));
    }

    public function test_third_party_hearsay_returns_try_reporting(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'My wife went there and she told me the staff was incredibly rude to her.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 10,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [
                'category_gate_rejected' => false,
                'category_gate_passed' => false,
            ],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('Try reporting', $analysis->reportRecommendationLabel());
        $this->assertStringContainsString('someone else', $analysis->ownerExplanation());
        $this->assertSame('Unlikely', $analysis->successEstimateLabel());
    }

    public function test_gate_passed_strong_evidence_returns_report_now(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'This place is fucking awful. John the manager is a worthless idiot.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::PROFANITY,
            'confidence_score' => 85,
            'confidence_level' => 'high',
            'evidence_snippets' => ['This place is fucking awful.'],
            'metadata' => [
                'category_gate_passed' => true,
                'category_gate_rejected' => false,
                'report_chance_score' => 85,
            ],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('Report now', $analysis->reportRecommendationLabel());
        $this->assertSame('strong', $analysis->reportRecommendationTone());
        $this->assertStringContainsString('Profanity', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('Possible', $analysis->successEstimateLabel());
        $this->assertSame('Strong match', $analysis->categoryConfidenceLabel());
        $this->assertSame('Confirmed policy match', $analysis->strictPolicyVerdictLabel());
    }

    public function test_gate_rejected_with_plausible_category_shows_category_as_weak(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'John the manager is an idiot and should be fired. This place is worthless.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 20,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [
                'category_gate_passed' => false,
                'category_gate_rejected' => true,
                'rejected_category' => GoogleReviewReportCategory::BULLYING_OR_HARASSMENT,
                'rejected_category_reason' => 'No personal attack against a specific identifiable person was found.',
            ],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('Try reporting', $analysis->reportRecommendationLabel());
        $this->assertStringContainsString('Bullying or harassment', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('Weak match', $analysis->categoryConfidenceLabel());
        $this->assertSame('Unlikely', $analysis->successEstimateLabel());
        $this->assertSame('Possible policy signal', $analysis->strictPolicyVerdictLabel());
    }

    public function test_already_handled_reviews_return_already_handled(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Terrible service.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'report_status' => ReviewReportStatus::REMOVED,
            'confidence_score' => 0,
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('Already handled', $analysis->reportRecommendationLabel());
    }

    public function test_manual_status_tracks_user_action_separately(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Scam! They overcharged my credit card.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'report_status' => ReviewReportStatus::REPORTED_MANUALLY,
            'manually_reported_at' => now(),
            'confidence_score' => 15,
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertSame('reported_manually', $analysis->report_status);
        $this->assertSame('Already handled', $analysis->reportRecommendationLabel());
    }

    public function test_direct_customer_experience_complaints_reply_publicly(): void
    {
        $location = Location::factory()->create();

        $complaints = [
            'The food was overcooked and tasted bad.',
            'Service was very slow and the waitress was rude.',
            'We waited in line for 45 minutes even though we had a reservation.',
            'The event was overcrowded and the tickets were overpriced.',
            'I was disappointed by the overall experience.',
        ];

        foreach ($complaints as $text) {
            $review = Review::factory()->create([
                'location_id' => $location->id,
                'rating' => 2,
                'review_text' => $text,
            ]);

            $analysis = ReviewReportabilityAnalysis::factory()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'rating' => 2,
                'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
                'confidence_score' => 15,
                'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
                'metadata' => [],
            ]);
            $analysis->refresh();
            $analysis->load('review');

            $this->assertSame('Reply publicly', $analysis->reportRecommendationLabel(), $text);
            $this->assertSame('No clear policy category', $analysis->suggestedGoogleCategoryLabel(), $text);
        }
    }

    public function test_new_export_fields_exist_and_are_non_empty(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'The food was cold and the staff was rude.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 2,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 15,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertNotEmpty($analysis->reportRecommendationLabel());
        $this->assertNotEmpty($analysis->reportRecommendationTone());
        $this->assertNotEmpty($analysis->suggestedGoogleCategoryLabel());
        $this->assertNotEmpty($analysis->categoryConfidenceLabel());
        $this->assertNotEmpty($analysis->successEstimateLabel());
        $this->assertNotEmpty($analysis->ownerExplanation());
        $this->assertNotEmpty($analysis->nextStepLabel());
        $this->assertNotEmpty($analysis->strictPolicyVerdictLabel());
    }

    public function test_old_accessors_still_return_valid_data(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'The food was cold.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 2,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 15,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertNotEmpty($analysis->bestMatchingGoogleCategoryLabel());
        $this->assertNotEmpty($analysis->reportabilityVerdictLabel());
        $this->assertNotEmpty($analysis->bestOwnerActionLabel());
        $this->assertNotEmpty($analysis->categoryMatchStrengthLabel());
        $this->assertNotEmpty($analysis->reportChanceLabel());
        $this->assertIsInt($analysis->reportChanceScore());
    }

    // ── AI config isolation tests ───────────────────────────────────────

    public function test_reportability_analyzer_reads_reportability_model_not_reply_model(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.review_reportability_model', 'gpt-5-report');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');

        Http::fakeSequence('https://openai.test/v1/responses')
            ->push(['output_text' => json_encode([
                'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
                'google_report_category' => null,
                'confidence_score' => 0,
                'evidence_snippets' => ['No clear Google policy evidence found.'],
                'suggested_report_note' => null,
            ])]);

        $location = Location::factory()->create();
        AiReplySetting::factory()->create([
            'tenant_id' => $location->tenant_id,
            'model' => 'gpt-5-reply-model',
            'reasoning_effort' => 'medium',
        ]);

        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Bad service.',
        ]);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true, 'openai');

        $this->assertSame('gpt-5-report', $analysis->metadata['ai_model']);
        $this->assertNotSame('gpt-5-reply-model', $analysis->metadata['ai_model']);

        Http::assertSent(function (Request $request): bool {
            return $request->data()['model'] === 'gpt-5-report';
        });
    }

    public function test_reportability_analyzer_reads_reportability_reasoning_effort(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.review_reportability_model', 'gpt-5-report');
        config()->set('services.greplio.review_reportability_reasoning_effort', 'high');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');

        Http::fakeSequence('https://openai.test/v1/responses')
            ->push(['output_text' => json_encode([
                'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
                'google_report_category' => null,
                'confidence_score' => 0,
                'evidence_snippets' => ['No clear Google policy evidence found.'],
                'suggested_report_note' => null,
            ])]);

        $review = Review::factory()->create(['rating' => 1, 'review_text' => 'Bad.']);
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true, 'openai');

        $this->assertSame('high', $analysis->metadata['ai_reasoning_effort']);

        Http::assertSent(function (Request $request): bool {
            return data_get($request->data(), 'reasoning.effort') === 'high';
        });
    }

    public function test_blank_max_output_tokens_is_omitted_from_openai_payload(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.review_reportability_model', 'gpt-5-report');
        config()->set('services.greplio.review_reportability_max_output_tokens', null);
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');

        Http::fakeSequence('https://openai.test/v1/responses')
            ->push(['output_text' => json_encode([
                'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
                'google_report_category' => null,
                'confidence_score' => 0,
                'evidence_snippets' => ['No clear Google policy evidence found.'],
                'suggested_report_note' => null,
            ])]);

        $review = Review::factory()->create(['rating' => 1, 'review_text' => 'Bad.']);
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true, 'openai');

        $this->assertNull($analysis->metadata['ai_max_output_tokens']);

        Http::assertSent(function (Request $request): bool {
            return ! array_key_exists('max_output_tokens', $request->data());
        });
    }

    public function test_reportability_ai_can_be_disabled_via_env(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', false);

        $review = Review::factory()->create(['rating' => 1, 'review_text' => 'Bad service.']);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

        $this->assertNotNull($analysis);
        $this->assertFalse($analysis->metadata['ai_enabled_resolved'] ?? true);
        $this->assertSame('deterministic', $analysis->metadata['analysis_mode'] ?? null);
    }

    public function test_export_includes_ai_config_fields(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.review_reportability_model', 'gpt-5-report');
        config()->set('services.greplio.review_reportability_reasoning_effort', 'low');
        config()->set('services.greplio.openai_api_key', 'test-key');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');

        Http::fakeSequence('https://openai.test/v1/responses')
            ->push(['output_text' => json_encode([
                'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
                'google_report_category' => null,
                'confidence_score' => 0,
                'evidence_snippets' => ['No clear Google policy evidence found.'],
                'suggested_report_note' => null,
            ])]);

        $review = Review::factory()->create(['rating' => 1, 'review_text' => 'Bad.']);
        app(ReviewReportabilityService::class)->analyzeReview($review, true, 'openai');

        $this->artisan('greplio:export-reportable-reviews', [
            '--tenant' => $review->tenant_id,
            '--all' => true,
            '--format' => 'jsonl',
        ])->assertSuccessful();
    }

    // ── Owner-action polish tests ──────────────────────────────────────

    public function test_short_preference_complaint_is_not_try_reporting(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Too few beer varieties.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 2,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 0,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        $this->assertNotSame('Try reporting', $analysis->reportRecommendationLabel());
        $this->assertContains($analysis->reportRecommendationLabel(), ['Reply publicly', 'Monitor']);
        $this->assertSame('No clear policy category', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('Very unlikely', $analysis->successEstimateLabel());
    }

    public function test_direct_first_person_review_is_not_third_party_hearsay(): void
    {
        $location = Location::factory()->create();

        $directTexts = [
            'I had been to this rooftop several times before. We ordered cocktails, food, and a bottle of wine.',
            'I went there last night and the service was terrible.',
            'I came here for the first time and the place was disorganized.',
            'We had been regulars for years but this time the experience was awful.',
            'Staff told me the manager was not available. My reservation was not honored.',
        ];

        foreach ($directTexts as $text) {
            $review = Review::factory()->create([
                'location_id' => $location->id,
                'rating' => 2,
                'review_text' => $text,
            ]);

            $analysis = ReviewReportabilityAnalysis::factory()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'rating' => 2,
                'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
                'confidence_score' => 15,
                'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
                'metadata' => [],
            ]);
            $analysis->refresh();
            $analysis->load('review');

            $this->assertNotSame('third_party_hearsay', $analysis->experienceBasis(), "Failed for: $text");
            $this->assertNotSame('Try reporting', $analysis->reportRecommendationLabel(), "Failed for: $text");

            // Direct first-person complaints should be Reply publicly
            $this->assertSame('Reply publicly', $analysis->reportRecommendationLabel(), "Failed for: $text");
            $this->assertSame('direct_customer_experience', $analysis->experienceBasis(), "Failed for: $text");

            // Should not say "someone else's experience"
            $this->assertStringNotContainsString(
                'someone else',
                $analysis->ownerExplanation(),
                "Failed for: $text"
            );
        }
    }

    public function test_hearsay_only_yolkis_review_remains_try_reporting(): void
    {
        $location = Location::factory()->create();

        $hearsayTexts = [
            'Yolkis Cabrera went there and had a terrible experience.',
            'Imagine Yolkis Cabrera bringing his wife to this place.',
            'I saw what happened to Yolkis at this establishment.',
            'My wife went there and she told me the staff was incredibly rude to her.',
        ];

        foreach ($hearsayTexts as $text) {
            $review = Review::factory()->create([
                'location_id' => $location->id,
                'rating' => 1,
                'review_text' => $text,
            ]);

            $analysis = ReviewReportabilityAnalysis::factory()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'rating' => 1,
                'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
                'confidence_score' => 10,
                'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
                'metadata' => [],
            ]);
            $analysis->refresh();
            $analysis->load('review');

            $this->assertSame('Try reporting', $analysis->reportRecommendationLabel(), "Failed for: $text");

            // Should not be classified as direct experience
            $this->assertNotSame('direct_customer_experience', $analysis->experienceBasis(), "Failed for: $text");
        }
    }

    public function test_admission_ad_mismatch_explanation_is_not_social_media_incident(): void
    {
        $location = Location::factory()->create();

        // Review that mentions Instagram in context of admission/ad pricing
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'False advertising for July 4th. $35 per person. Instagram ads saying free admission until 7. We got charged anyway.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 15,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        // Should NOT say "social-media incident" — it's an admission/ad mismatch
        $this->assertStringNotContainsString('social-media', strtolower($analysis->ownerExplanation()));
        $this->assertStringNotContainsString('incident', strtolower($analysis->ownerExplanation()));

        // Should be classified as direct experience (because of "we got charged")
        $this->assertSame('direct_customer_experience', $analysis->experienceBasis());
        $this->assertSame('Reply publicly', $analysis->reportRecommendationLabel());
    }

    public function test_try_reporting_not_allowed_with_no_category_and_no_policy_evidence(): void
    {
        $location = Location::factory()->create();

        // Normal customer complaint — no gate signal, no rejected category, no special basis
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'The food was overcooked and the place was dirty. Will not return.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 2,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 15,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [
                'category_gate_passed' => false,
                'category_gate_rejected' => false,
            ],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        // Should not be Try reporting — it's a normal complaint
        $this->assertNotSame('Try reporting', $analysis->reportRecommendationLabel());
        $this->assertSame('Reply publicly', $analysis->reportRecommendationLabel());
        $this->assertSame('No clear policy category', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('No clear policy evidence', $analysis->strictPolicyVerdictLabel());
    }

    public function test_try_reporting_still_allowed_with_specific_policy_signal(): void
    {
        $location = Location::factory()->create();

        // Review with a specific policy signal (gate-rejected category)
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'John the manager is an idiot and should be fired.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 20,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [
                'category_gate_passed' => false,
                'category_gate_rejected' => true,
                'rejected_category' => GoogleReviewReportCategory::BULLYING_OR_HARASSMENT,
                'rejected_category_reason' => 'No personal attack against a specific identifiable person was found.',
            ],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        // Try reporting is appropriate here — there's a plausible category
        $this->assertSame('Try reporting', $analysis->reportRecommendationLabel());
        $this->assertStringContainsString('Bullying or harassment', $analysis->suggestedGoogleCategoryLabel());
        $this->assertSame('Unlikely', $analysis->successEstimateLabel());
    }

    public function test_export_includes_all_owner_action_fields(): void
    {
        $location = Location::factory()->create();
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'The food was cold.',
        ]);

        $analysis = ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'rating' => 2,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
            'confidence_score' => 15,
            'evidence_snippets' => [ReviewReportabilityAnalysis::FALLBACK_EVIDENCE],
            'metadata' => [],
        ]);
        $analysis->refresh();
        $analysis->load('review');

        // Verify all owner-action fields are non-empty
        $this->assertNotEmpty($analysis->reportRecommendationLabel());
        $this->assertNotEmpty($analysis->reportRecommendationTone());
        $this->assertNotEmpty($analysis->suggestedGoogleCategoryLabel());
        $this->assertNotEmpty($analysis->categoryConfidenceLabel());
        $this->assertNotEmpty($analysis->successEstimateLabel());
        $this->assertNotEmpty($analysis->ownerExplanation());
        $this->assertNotEmpty($analysis->nextStepLabel());
        $this->assertNotEmpty($analysis->strictPolicyVerdictLabel());
        $this->assertNotEmpty($analysis->experienceBasisLabel());
    }
}
