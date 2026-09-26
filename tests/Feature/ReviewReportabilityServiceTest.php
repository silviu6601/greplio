<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReviewReportabilityCategory;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewReportabilityEvent;
use App\Services\Greplio\ReviewReportabilityService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class ReviewReportabilityServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_one_two_and_three_star_reviews_are_analyzed_by_default(): void
    {
        foreach ([1, 2, 3] as $rating) {
            $review = $this->review($rating, 'This review says wrong business and not about this business.');

            $analysis = app(ReviewReportabilityService::class)->analyzeReview($review);

            $this->assertNotSame(ReviewReportabilityStatus::NOT_CHECKED, $analysis->status);
        }
    }

    public function test_four_and_five_star_reviews_are_skipped_by_default(): void
    {
        foreach ([4, 5] as $rating) {
            $review = $this->review($rating, 'Great visit.');

            $analysis = app(ReviewReportabilityService::class)->analyzeReview($review);

            $this->assertSame(ReviewReportabilityStatus::NOT_CHECKED, $analysis->status);
            $this->assertSame('rating_above_default_threshold', $analysis->metadata['skip_reason']);
        }
    }

    public function test_deterministic_signals_map_to_current_google_report_categories(): void
    {
        $cases = [
            ['Wrong business. This is about local politics and an election.', GoogleReviewReportCategory::LOW_QUALITY_INFORMATION],
            ['The manager is an asshole and this place is shit.', GoogleReviewReportCategory::PROFANITY],
            ['John the manager is worthless and should be fired.', GoogleReviewReportCategory::BULLYING_OR_HARASSMENT],
            ['Go back to your country.', GoogleReviewReportCategory::DISCRIMINATION_OR_HATE_SPEECH],
            ['Call me at 555-123-4567 or email private@example.com.', GoogleReviewReportCategory::PERSONAL_INFORMATION],
        ];

        foreach ($cases as [$text, $category]) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertSame($category, $analysis->recommended_policy_category);
        }
    }

    public function test_normal_negative_experience_maps_to_not_reportable(): void
    {
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(2, 'I waited 30 minutes, the service was slow, and the food was cold.'), true);

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        $this->assertNull($analysis->suggested_report_note);
        $this->assertSame('Monitor only / respond normally', $analysis->metadata['recommended_action']);
        $this->assertStringContainsString('negative customer experience', $analysis->metadata['why_not']);
    }

    public function test_low_rating_short_or_scam_complaint_is_not_automatically_low_quality_or_harmful(): void
    {
        foreach (['Terrible', 'One star'] as $text) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertNull($analysis->recommended_policy_category);
            $this->assertContains($analysis->status, [
                ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
                ReviewReportabilityStatus::NOT_REPORTABLE,
            ]);
            $this->assertNull($analysis->suggested_report_note);
        }

        foreach (['Scam', 'This place is a scam because the reservation was not honored.', 'False advertising at the paid event.'] as $text) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
            $this->assertNull($analysis->recommended_policy_category);
            /*
             * Step 45 — semantic refresh. The engine now explains the conclusion
             * in customer-safe language ("Mostly a customer experience dispute.
             * Google usually does not remove reviews only because the business
             * disputes the experience.") instead of the short historical label.
             * The business contract is unchanged: no reportable policy category.
             */
            $joinedEvidence = implode(' ', $analysis->evidence_snippets);
            $this->assertNotContains('No clear Google policy evidence found.', $analysis->evidence_snippets);
            $this->assertStringContainsString('dispute', mb_strtolower($joinedEvidence));
            $this->assertStringContainsString('does not remove reviews', $joinedEvidence);
            $this->assertSame('Respond normally or dismiss from reportability review', $analysis->metadata['recommended_action']);
            $this->assertNull($analysis->suggested_report_note);
        }
    }

    public function test_rating_only_one_star_is_insufficient_evidence(): void
    {
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, ''), true);

        $this->assertSame(ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE, $analysis->status);
        $this->assertSame('Rating-only reviews do not provide clear policy evidence by themselves.', $analysis->metadata['why_not']);
    }

    public function test_ad_solicitation_maps_to_low_quality_information_with_evidence(): void
    {
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'Visit my website for discount code deals call now.'), true);

        $this->assertSame(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $analysis->recommended_policy_category);
        $this->assertContains($analysis->status, [
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
        ]);
        $this->assertNotEmpty($analysis->evidence_snippets);
        $this->assertNotContains('repeated_generic_text', $analysis->evidence_snippets);
    }

    public function test_off_topic_and_gibberish_map_to_low_quality_information(): void
    {
        foreach (['Wrong business. This is about the shop next door.', 'asdf qwer zxcv gibberish'] as $text) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertSame(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $analysis->recommended_policy_category);
            $this->assertContains($analysis->status, [
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ]);
        }
    }

    public function test_profanity_and_sexually_explicit_content_map_to_profanity(): void
    {
        foreach (['The manager is an asshole and this place is shit.', 'This review has porn and sexually explicit language.'] as $text) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertSame(GoogleReviewReportCategory::PROFANITY, $analysis->recommended_policy_category);
        }
    }

    public function test_self_harm_and_dangerous_instructions_map_to_harmful(): void
    {
        foreach (['This explains how to hurt yourself.', 'This explains how to make a bomb.'] as $text) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertSame(GoogleReviewReportCategory::HARMFUL, $analysis->recommended_policy_category);
        }
    }

    public function test_repeated_generic_text_alone_does_not_create_possible_reportability(): void
    {
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'bad bad bad bad night night night night'), true);

        $this->assertNotSame(ReviewReportabilityStatus::POSSIBLY_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        $this->assertStringContainsString('No clear Google policy evidence found.', implode(' ', $analysis->evidence_snippets));
        $this->assertNull($analysis->suggested_report_note);
    }

    public function test_similar_complaints_about_same_event_are_not_automatically_fake_spam(): void
    {
        foreach ([
            'The event was overbooked and our reservation was not honored after a long wait.',
            'Our reservation was not honored because the same event was overbooked and disorganized.',
            'Long wait at the overbooked event even though we had a reservation.',
        ] as $text) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
            $this->assertNull($analysis->recommended_policy_category);
            $this->assertNotContains('fake_engagement_or_spam:repeated_generic_text', $analysis->matched_signals);
        }
    }

    public function test_normal_reservation_overbooking_service_wait_and_staff_complaints_are_not_spam_or_dangerous(): void
    {
        foreach ([
            'They overbooked the room, lost our reservation, and charged a high cover.',
            'The staff was rude, service was slow, and we waited for an hour.',
        ] as $text) {
            $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, $text), true);

            $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
            $this->assertNull($analysis->recommended_policy_category);
        }
    }

    public function test_legal_defamation_issue_is_not_a_report_candidate(): void
    {
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'The owner is a criminal and stole from me. I hired a lawyer.'), true);

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        $this->assertStringContainsString('consult legal counsel', strtolower($analysis->disclaimer));
    }

    public function test_dangerous_harassment_and_privacy_require_policy_text_support(): void
    {
        $normal = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'The photo shoot was late and the service was bad.'), true);
        $dangerous = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'I will burn down this place.'), true);
        $harassment = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'John is worthless and should be fired.'), true);
        $privacy = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'Call her at 555-123-4567.'), true);

        $this->assertNotSame(GoogleReviewReportCategory::HARMFUL, $normal->recommended_policy_category);
        $this->assertSame(GoogleReviewReportCategory::HARMFUL, $dangerous->recommended_policy_category);
        $this->assertSame(ReviewReportabilityStatus::LIKELY_REPORTABLE, $dangerous->status);
        $this->assertSame(GoogleReviewReportCategory::BULLYING_OR_HARASSMENT, $harassment->recommended_policy_category);
        $this->assertSame(GoogleReviewReportCategory::PERSONAL_INFORMATION, $privacy->recommended_policy_category);
    }

    public function test_internal_topic_labels_do_not_become_dangerous_evidence(): void
    {
        $review = $this->review(1, 'The event was disorganized and service was disappointing.');
        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'topics' => ['service', 'wait_time', 'staff', 'safety'],
            'complaint_categories' => ['dangerous_or_illegal_content', 'service'],
        ]);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review->refresh(), true);
        $joinedEvidence = implode(' ', $analysis->evidence_snippets);

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        /*
         * Step 45 — semantic refresh. The engine may *describe* the complaint
         * (food/service, wait time, staff) while explaining why it is not a
         * Google policy violation; what must never happen is a fabricated
         * reportable category. Assert the policy outcome, not the vocabulary.
         */
        $this->assertStringContainsString('customer experience', mb_strtolower($joinedEvidence));
        foreach (['dangerous_or_illegal_content', 'harassment', 'hate_speech', 'impersonation'] as $policyCategory) {
            $this->assertStringNotContainsString($policyCategory, $joinedEvidence);
        }
    }

    public function test_evidence_snippets_are_short_and_redacted(): void
    {
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'My phone is 555-123-4567 and email is private@example.com and home address is 123 Main Street.'), true);

        $joined = implode(' ', $analysis->evidence_snippets);

        $this->assertStringContainsString('[redacted-phone]', $joined);
        $this->assertStringContainsString('[redacted-email]', $joined);
        $this->assertStringNotContainsString('555-123-4567', $joined);
        $this->assertStringNotContainsString('private@example.com', $joined);
    }

    public function test_evidence_uses_exact_review_phrase_or_clear_fallback(): void
    {
        $offTopic = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'Wrong business. I meant the shop next door.'), true);
        $normal = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'The reservation process was disorganized and disappointing.'), true);

        $this->assertContains('Wrong business.', $offTopic->evidence_snippets);
        $this->assertStringContainsString('does not remove reviews', implode(' ', $normal->evidence_snippets));
    }

    public function test_raw_provider_payloads_profile_urls_and_images_are_not_used_or_stored(): void
    {
        $review = $this->review(1, 'Wrong business and unrelated politics.');
        $review->update([
            'raw_payload' => ['secret_raw' => 'do-not-copy'],
            'reviewer_profile_url' => 'https://profiles.example/private',
            'reviewer_profile_image_url' => 'https://images.example/private.jpg',
        ]);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);
        $serialized = json_encode($analysis->toArray());

        $this->assertStringNotContainsString('do-not-copy', $serialized);
        $this->assertStringNotContainsString('profiles.example', $serialized);
        $this->assertStringNotContainsString('images.example', $serialized);
    }

    public function test_suggested_note_and_public_response_are_safe_and_professional(): void
    {
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'Wrong business and not about this business.'), true);
        $normal = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'The reservation process was disorganized and disappointing.'), true);

        $this->assertStringContainsString('Please review under that category.', $analysis->suggested_report_note);
        $this->assertNull($normal->suggested_report_note);
        $this->assertStringNotContainsString('this is fake', strtolower($analysis->suggested_public_response));
        $this->assertStringNotContainsString('legal', strtolower($analysis->suggested_public_response));
        $this->assertStringContainsString('contact our management team', strtolower($analysis->suggested_public_response));
    }

    public function test_manual_reported_marking_and_status_updates_work(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = $this->review(1, 'Wrong business.', $location);
        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

        $reported = app(ReviewReportabilityService::class)->markManuallyReported($analysis, $user, ['case' => 'manual']);
        $this->assertSame(ReviewReportStatus::REPORTED_MANUALLY, $reported->report_status);
        $this->assertNotNull($reported->manually_reported_at);
        $this->assertSame($user->id, $reported->manually_reported_by);

        $updated = app(ReviewReportabilityService::class)->updateReportStatus($reported, ReviewReportStatus::REJECTED_BY_GOOGLE, $user);

        $this->assertSame(ReviewReportStatus::REJECTED_BY_GOOGLE, $updated->report_status);
        $this->assertSame(3, ReviewReportabilityEvent::query()->where('review_reportability_analysis_id', $analysis->id)->count());
    }

    public function test_command_dry_run_writes_nothing_and_prints_safe_counts(): void
    {
        $review = $this->review(1, 'Wrong business. '.str_repeat('Long detail. ', 180).'do-not-send-tail');

        $this->artisan('greplio:analyze-review-reportability', [
            '--tenant-id' => $review->tenant_id,
            '--dry-run' => true,
        ])->expectsOutputToContain('tenant_id: '.$review->tenant_id.' location_id: '.$review->location_id.' checked: 1 analyzed: 1 skipped: 0')
            ->expectsOutput('total_checked: 1')
            ->expectsOutput('total_analyzed: 1')
            ->expectsOutput('total_skipped: 0')
            ->assertSuccessful();

        $this->assertSame(0, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_new_analyze_reportable_reviews_command_dry_run_writes_nothing(): void
    {
        $review = $this->review(1, 'Slow service and high prices.');

        $this->artisan('greplio:analyze-reportable-reviews', [
            '--tenant' => $review->tenant_id,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('policy_hash:')
            /*
             * Step 45 — semantic refresh. The dry-run line now reports the
             * analysis provenance first and the verdict on its own line, so the
             * assertion targets the current contract (this review is checked,
             * no category is proposed and nothing is written) instead of the
             * retired single-line format.
             */
            ->expectsOutputToContain("review_id: {$review->id} analysis_source:")
            ->expectsOutputToContain('-> '.ReviewReportabilityStatus::NOT_REPORTABLE.' category:')
            ->expectsOutput('total_checked: 1')
            ->expectsOutput('total_written: 0')
            ->assertSuccessful();

        $this->assertSame(0, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_command_requires_tenant_id_unless_all_tenants_is_provided(): void
    {
        $this->artisan('greplio:analyze-review-reportability')
            ->expectsOutput('Provide --tenant-id or explicitly pass --all-tenants.')
            ->assertFailed();
    }

    public function test_command_analyzes_all_locations_for_tenant_by_default(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->review(1, 'Wrong business.', $locationA);
        $this->review(2, 'I worked there as a former employee.', $locationB);

        $this->artisan('greplio:analyze-review-reportability', [
            '--tenant-id' => $tenant->id,
        ])->expectsOutputToContain('location_id: '.$locationA->id.' checked: 1')
            ->expectsOutputToContain('location_id: '.$locationB->id.' checked: 1')
            ->expectsOutput('total_checked: 2')
            ->assertSuccessful();

        $this->assertSame(2, ReviewReportabilityAnalysis::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_command_all_tenants_analyzes_all_tenants_safely(): void
    {
        $reviewA = $this->review(1, 'Wrong business.');
        $reviewB = $this->review(2, 'I worked there.');

        $this->artisan('greplio:analyze-review-reportability', [
            '--all-tenants' => true,
        ])->assertSuccessful();

        $this->assertSame(1, ReviewReportabilityAnalysis::query()->where('review_id', $reviewA->id)->count());
        $this->assertSame(1, ReviewReportabilityAnalysis::query()->where('review_id', $reviewB->id)->count());
    }

    public function test_provider_override_works_for_deterministic(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.openai_api_key', 'sk-test');
        config()->set('services.greplio.review_reportability_model', 'gpt-test');
        $review = $this->review(1, 'Wrong business.');

        $this->artisan('greplio:analyze-review-reportability', [
            '--tenant-id' => $review->tenant_id,
            '--provider' => 'deterministic',
        ])->assertSuccessful();

        $analysis = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame('deterministic_v1', $analysis->metadata['provider_used']);
    }

    public function test_openai_enabled_and_configured_uses_ai_provider_with_safe_payload(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.openai_api_key', 'sk-test');
        config()->set('services.greplio.review_reportability_model', 'gpt-test');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => json_encode([
                    'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                    'google_report_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
                    'confidence_score' => 66,
                    'confidence_level' => 'medium',
                    'evidence_snippets' => ['Wrong business.'],
                    'matched_signals' => ['off_topic:wrong business'],
                    'missing_evidence' => ['Verify business records.'],
                    'recommended_google_reason' => 'Low quality information',
                    'suggested_report_note' => 'May be off topic. Google decides.',
                    'suggested_public_response' => 'We take feedback seriously. Please contact our management team directly so we can investigate.',
                    'owner_action_checklist' => ['Verify records.'],
                    'disclaimer' => 'Greplio does not report automatically. Google decides whether the review violates policy.',
                ]),
            ]),
        ]);

        $review = $this->review(1, 'Wrong business.');
        $review->update([
            'raw_payload' => ['secret_raw' => 'do-not-send'],
            'reviewer_profile_url' => 'https://profiles.example/private',
            'reviewer_profile_image_url' => 'https://images.example/private.jpg',
        ]);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

        $this->assertSame('openai_v1', $analysis->metadata['provider_used']);
        $this->assertFalse($analysis->metadata['fallback_used']);
        $this->assertSame(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $analysis->recommended_policy_category);
        $this->assertArrayHasKey('policy_source_status', $analysis->metadata);
        $this->assertArrayHasKey('policy_last_checked_at', $analysis->metadata);
        $this->assertSame($analysis->policy_source_version, $analysis->metadata['policy_snapshot_version']);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();
            $body = json_encode($payload);

            $this->assertArrayNotHasKey('max_output_tokens', $payload);
            $this->assertSame('low', data_get($payload, 'reasoning.effort'));

            return ! str_contains($body, 'do-not-send')
                && ! str_contains($body, 'profiles.example')
                && ! str_contains($body, 'images.example')
                && ! str_contains($body, 'do-not-send-tail')
                && str_contains($body, 'safe_review_context');
        });
    }

    public function test_possibly_reportable_ai_payload_requires_valid_google_category_evidence_and_note(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.openai_api_key', 'sk-test');
        config()->set('services.greplio.review_reportability_model', 'gpt-test');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => json_encode([
                    'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                    'google_report_category' => ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM,
                    'confidence_score' => 66,
                    'confidence_level' => 'medium',
                    'evidence_snippets' => ['repeated_generic_text'],
                    'matched_signals' => ['fake_engagement_or_spam:repeated_generic_text'],
                    'suggested_report_note' => 'Report this as spam.',
                    'suggested_public_response' => 'Please contact us.',
                    'owner_action_checklist' => ['Verify records.'],
                    'disclaimer' => 'Google decides whether the review violates policy.',
                ]),
            ]),
        ]);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview(
            $this->review(1, 'The staff was rude and the service was slow.'),
            true,
            'openai',
        );

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        $this->assertStringContainsString('does not remove reviews', implode(' ', $analysis->evidence_snippets));
        $this->assertNull($analysis->suggested_report_note);
    }

    public function test_openai_provider_falls_back_to_deterministic_without_external_call(): void
    {
        config()->set('services.greplio.review_reportability_ai_enabled', true);
        config()->set('services.greplio.openai_api_key', 'sk-test');
        config()->set('services.greplio.review_reportability_model', 'gpt-test');

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($this->review(1, 'Wrong business and local politics.'), true, 'openai');

        $this->assertSame('deterministic_v1', $analysis->metadata['provider_used']);
        $this->assertTrue($analysis->metadata['fallback_used']);
        $this->assertSame(GoogleReviewReportCategory::LOW_QUALITY_INFORMATION, $analysis->recommended_policy_category);
    }

    public function test_idempotency_prevents_duplicate_analyses(): void
    {
        $review = $this->review(1, 'Wrong business.');
        app(ReviewReportabilityService::class)->analyzeReview($review);
        app(ReviewReportabilityService::class)->analyzeReview($review);

        $this->assertSame(1, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_force_reanalysis_downgrades_weak_existing_fake_spam_and_preserves_manual_report_status(): void
    {
        $review = $this->review(1, 'This place is a scam because our reservation was not honored.');
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM,
            'evidence_snippets' => ['repeated_generic_text'],
            'matched_signals' => ['fake_engagement_or_spam:repeated_generic_text'],
            'report_status' => ReviewReportStatus::REPORTED_MANUALLY,
        ]);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        $this->assertStringContainsString('dispute', mb_strtolower(implode(' ', $analysis->evidence_snippets)));
        $this->assertSame(ReviewReportStatus::REPORTED_MANUALLY, $analysis->report_status);
    }

    public function test_force_reanalysis_downgrades_weak_existing_dangerous_illegal_rows(): void
    {
        $review = $this->review(1, 'The staff was rude, the wait was long, and the event was disorganized.');
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            'recommended_policy_category' => ReviewReportabilityCategory::DANGEROUS_OR_ILLEGAL_CONTENT,
            'evidence_snippets' => ['service wait_time staff'],
            'matched_signals' => ['dangerous_or_illegal_content:service'],
        ]);

        $analysis = app(ReviewReportabilityService::class)->analyzeReview($review, true);

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        $this->assertStringContainsString('does not remove reviews', implode(' ', $analysis->evidence_snippets));
    }

    public function test_new_analyze_reportable_reviews_command_reports_cleanup_counts_and_preserves_manual_status(): void
    {
        $review = $this->review(1, 'False advertising for July 4th sucks.');
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => ReviewReportabilityCategory::FAKE_ENGAGEMENT_OR_SPAM,
            'evidence_snippets' => ['repeated_generic_text'],
            'matched_signals' => ['fake_engagement_or_spam:repeated_generic_text'],
            'report_status' => ReviewReportStatus::REPORTED_MANUALLY,
        ]);

        $this->artisan('greplio:analyze-reportable-reviews', [
            '--tenant' => $review->tenant_id,
            '--refresh-policy' => true,
            '--force' => true,
        ])
            ->expectsOutput('manual_status_preserved: yes')
            ->expectsOutput('invalid_categories_cleaned: 1')
            ->expectsOutput('internal_evidence_cleaned: 1')
            ->expectsOutput('possibly_reportable_downgraded_without_category: 1')
            ->assertSuccessful();

        $analysis = ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->firstOrFail();

        $this->assertSame(ReviewReportabilityStatus::NOT_REPORTABLE, $analysis->status);
        $this->assertNull($analysis->recommended_policy_category);
        $this->assertStringContainsString('dispute', mb_strtolower(implode(' ', $analysis->evidence_snippets)));
        $this->assertSame(ReviewReportStatus::REPORTED_MANUALLY, $analysis->report_status);
    }

    public function test_events_migration_is_idempotent_when_table_already_exists(): void
    {
        $migration = require database_path('migrations/2026_06_07_200903_create_review_reportability_events_table.php');

        $migration->up();

        $this->assertTrue(Schema::hasTable('review_reportability_events'));
        $this->assertTrue(Schema::hasColumn('review_reportability_events', 'review_reportability_analysis_id'));
        $this->assertTrue(Schema::hasColumn('review_reportability_events', 'tenant_id'));
        $this->assertTrue(Schema::hasColumn('review_reportability_events', 'location_id'));
        $this->assertTrue(Schema::hasColumn('review_reportability_events', 'review_id'));
        $this->assertTrue(Schema::hasColumn('review_reportability_events', 'user_id'));
    }

    public function test_events_migration_uses_short_explicit_constraint_names(): void
    {
        $migration = file_get_contents(database_path('migrations/2026_06_07_200903_create_review_reportability_events_table.php'));

        $this->assertStringContainsString('rra_events_analysis_idx', $migration);
        $this->assertStringContainsString('rra_events_analysis_fk', $migration);
        $this->assertStringContainsString('rra_events_tenant_idx', $migration);
        $this->assertStringContainsString('rra_events_tenant_fk', $migration);
        $this->assertStringContainsString('rra_events_location_idx', $migration);
        $this->assertStringContainsString('rra_events_location_fk', $migration);
        $this->assertStringContainsString('rra_events_review_idx', $migration);
        $this->assertStringContainsString('rra_events_review_fk', $migration);
        $this->assertStringContainsString('rra_events_user_idx', $migration);
        $this->assertStringContainsString('rra_events_user_fk', $migration);
        $this->assertStringNotContainsString('->constrained()', $migration);
    }

    public function test_tenant_isolation_for_location_bulk_analysis(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLocation = Location::factory()->create();
        $review = $this->review(1, 'Wrong business.', $location);
        $otherReview = $this->review(1, 'Wrong business.', $otherLocation);

        app(ReviewReportabilityService::class)->analyzeLowRatingReviewsForLocation($location);

        $this->assertSame(1, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
        $this->assertSame(0, ReviewReportabilityAnalysis::query()->where('review_id', $otherReview->id)->count());
    }

    private function review(int $rating, string $text, ?Location $location = null): Review
    {
        $location ??= Location::factory()->create();

        return Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_text' => $text,
            'review_url' => 'https://www.google.com/maps/contrib/123/reviews',
            'raw_payload' => [
                'source' => 'factory',
                'should_not_be_used' => 'raw',
            ],
        ]);
    }
}
