<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use Illuminate\Support\Facades\Http;

class GreplioRegenerateReviewRepliesCommandTest extends FeatureTest
{
    public function test_regeneration_command_skips_published_and_manually_edited_replies(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);

        $candidate = $this->lowQualityDraft($tenant->id, $location->id);
        $published = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'published_at' => now(),
        ]);
        $manual = $this->lowQualityDraft($tenant->id, $location->id);
        ReviewReplyDraftEvent::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_draft_id' => $manual->id,
            'review_id' => $manual->review_id,
            'event_type' => ReviewReplyDraftEventType::DRAFT_EDITED,
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
        ])->assertSuccessful();

        $this->assertNotSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $candidate->refresh()->draft_text,
        );
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $published->refresh()->draft_text,
        );
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $manual->refresh()->draft_text,
        );
    }

    public function test_regeneration_command_dry_run_does_not_write_changes(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id);
        $originalUpdatedAt = $draft->updated_at;

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $draft->fresh()->draft_text,
        );
        $this->assertEquals($originalUpdatedAt, $draft->fresh()->updated_at);
    }

    public function test_audit_command_reports_relaxed_quality_without_writing_changes(): void
    {
        config()->set('services.greplio.openai_reply_model', 'gpt-5.6-terra');
        config()->set('services.greplio.openai_reply_reasoning_effort', 'low');
        config()->set('services.greplio.openai_reply_max_output_tokens', null);
        config()->set('services.greplio.ai_reply_max_length', null);
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id);
        $originalUpdatedAt = $draft->updated_at;

        $this->artisan('greplio:audit-review-reply-quality', [
            '--tenant' => $tenant->id,
            '--limit' => 10,
        ])->expectsOutputToContain('Total replies: 1')
            ->expectsOutputToContain('model: gpt-5.6-terra')
            ->expectsOutputToContain('reasoning_effort: low')
            ->expectsOutputToContain('max_output_tokens: null')
            ->expectsOutputToContain('deprecated_max_length_present: no')
            ->expectsOutputToContain('deprecated_max_length_used: no')
            ->expectsOutputToContain('U count: 1')
            ->expectsOutputToContain('provider_attempted=no count: 1')
            ->expectsOutputToContain('Evaluator rejection count: 0')
            ->assertSuccessful();

        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $draft->fresh()->draft_text,
        );
        $this->assertEquals($originalUpdatedAt, $draft->fresh()->updated_at);
    }

    public function test_regeneration_uses_configured_model_and_reports_generation_configuration(): void
    {
        config()->set('services.greplio.ai_reply_drafts_enabled', true);
        config()->set('services.greplio.reply_draft_provider', 'openai');
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_reply_model', 'gpt-5.6-sol');
        config()->set('services.greplio.openai_reply_reasoning_effort', 'low');
        config()->set('services.greplio.openai_reply_max_output_tokens', null);
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => 'Thanks for the review. We are glad the coffee and service stood out.',
            ]),
        ]);
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--review' => $draft->review_id,
        ])->expectsOutputToContain('model: gpt-5.6-sol')
            ->expectsOutputToContain('reasoning_effort: low')
            ->expectsOutputToContain('max_output_tokens: null')
            ->expectsOutputToContain('google_api_calls: 0')
            ->assertSuccessful();

        Http::assertSent(fn ($request): bool => $request['model'] === 'gpt-5.6-sol' && ! isset($request['max_output_tokens']));
        $this->assertSame('A', $draft->fresh()->generation_source_label);
        $this->assertSame(0, (int) data_get($draft->fresh()->metadata, 'google_api_calls', 0));
    }

    public function test_audit_command_flags_invented_details_and_broken_diacritics(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Berăria Veche',
            'city' => 'Iași',
        ]);

        $draft = $this->lowQualityDraft($tenant->id, $location->id, [
            'draft_text' => 'Thank you for the kind review. We are glad the service stood out and the wait time was short at Ber ria Veche.',
        ]);
        $draft->review->update([
            'review_text' => 'Great coffee.',
            'original_review_text' => 'Great coffee.',
        ]);
        $draft->analysisResult->update([
            'topics' => ['coffee'],
            'praise_categories' => ['coffee'],
            'complaint_categories' => [],
        ]);

        $this->artisan('greplio:audit-review-reply-quality', [
            '--tenant' => $tenant->id,
            '--limit' => 10,
        ])->expectsOutputToContain('possible_invented_detail:wait time')
            ->expectsOutputToContain('broken_diacritics')
            ->assertSuccessful();
    }

    public function test_audit_grounds_singular_plural_and_service_concepts_in_text_used_for_reply(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $grounded = $this->lowQualityDraft($tenant->id, $location->id, [
            'draft_text' => 'Thank you for mentioning the cocktails and service.',
            'metadata' => ['text_used_for_reply' => 'Great cocktail and attentive waiter.'],
        ]);
        $grounded->review->update(['review_text' => 'Translated text without those concepts.']);
        $invented = $this->lowQualityDraft($tenant->id, $location->id, [
            'draft_text' => 'Thank you. We appreciate the service.',
            'metadata' => ['text_used_for_reply' => 'Great location.'],
        ]);
        $groundedConcepts = [
            ['wait time', 'We are sorry about the wait time.', 'Waited over an hour and it was slow.'],
            ['price', 'Thank you for commenting on the price.', 'It was pricey—save your money.'],
            ['atmosphere', 'We appreciate your thoughts on the atmosphere.', 'Great vibes in the outdoor setting.'],
            ['service', 'Thank you for noting the service.', 'The bartender and staff were friendly.'],
            ['reservation', 'We are sorry about the reservation.', 'Our booking and table seating were delayed.'],
            ['cocktail', 'Thank you for mentioning the cocktails.', 'The cocktail and wine were good.'],
            ['view', 'We are glad you enjoyed the view.', 'The rooftop Manhattan skyline was beautiful.'],
        ];
        $groundedDrafts = collect($groundedConcepts)->map(function (array $concept) use ($tenant, $location): array {
            $draft = $this->lowQualityDraft($tenant->id, $location->id, [
                'draft_text' => $concept[1],
                'metadata' => ['text_used_for_reply' => $concept[2]],
            ]);

            return [$concept[0], $draft];
        });
        $inventedWait = $this->lowQualityDraft($tenant->id, $location->id, [
            'draft_text' => 'We are sorry about the wait time.',
            'metadata' => ['text_used_for_reply' => 'The coffee was cold.'],
        ]);

        $command = $this->artisan('greplio:audit-review-reply-quality', ['--tenant' => $tenant->id])
            ->expectsOutputToContain('review_id='.$invented->review_id.' | problem=possible_invented_detail:service')
            ->expectsOutputToContain('review_id='.$inventedWait->review_id.' | problem=possible_invented_detail:wait time')
            ->doesntExpectOutputToContain('review_id='.$grounded->review_id.' | problem=possible_invented_detail:cocktail')
            ->doesntExpectOutputToContain('review_id='.$grounded->review_id.' | problem=possible_invented_detail:service');

        foreach ($groundedDrafts as [$label, $draft]) {
            $command->doesntExpectOutputToContain('review_id='.$draft->review_id.' | problem=possible_invented_detail:'.$label);
        }

        $command->assertSuccessful();
    }

    public function test_overwrite_all_local_rotates_rating_only_variants_per_location(): void
    {
        $tenant = $this->createTenant();
        $englishLocation = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'US']);
        $romanianLocation = Location::factory()->create(['tenant_id' => $tenant->id, 'country' => 'RO']);

        foreach ([1, 5] as $rating) {
            foreach (range(1, 4) as $index) {
                $review = Review::factory()->create([
                    'tenant_id' => $tenant->id,
                    'location_id' => $englishLocation->id,
                    'rating' => $rating,
                    'review_text' => null,
                    'original_review_text' => null,
                    'original_language' => 'en',
                    'reviewer_name' => 'Reviewer '.$index,
                ]);
                ReviewReplyDraft::factory()->create([
                    'tenant_id' => $tenant->id,
                    'location_id' => $englishLocation->id,
                    'review_id' => $review->id,
                    'draft_text' => 'Repeated old reply.',
                ]);
            }
        }

        foreach (range(1, 4) as $index) {
            $review = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $romanianLocation->id,
                'rating' => 5,
                'review_text' => null,
                'original_review_text' => null,
                'original_language' => 'ro',
                'reviewer_name' => 'Recenzent '.$index,
            ]);
            ReviewReplyDraft::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $romanianLocation->id,
                'review_id' => $review->id,
                'draft_text' => 'Răspuns vechi repetat.',
            ]);
        }

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--overwrite-all-local' => true,
            '--no-provider' => true,
            '--force' => true,
        ])->expectsOutputToContain('google_api_calls: 0')
            ->expectsOutputToContain('fallback_saved: 12')
            ->assertSuccessful();

        foreach ([[1, $englishLocation->id], [5, $englishLocation->id], [5, $romanianLocation->id]] as [$rating, $locationId]) {
            $drafts = ReviewReplyDraft::query()
                ->where('location_id', $locationId)
                ->whereHas('review', fn ($query) => $query->where('rating', $rating))
                ->get();

            $this->assertLessThanOrEqual(4, $drafts->pluck('draft_text')->unique()->count());
            $this->assertGreaterThanOrEqual(1, $drafts->pluck('draft_text')->unique()->count());
            // Rating-only fallback when AI is disabled
            $this->assertTrue($drafts->every(fn (ReviewReplyDraft $draft): bool => str_contains((string) data_get($draft->metadata, 'final_selection_reason', ''), 'preflight_failure')));
            $this->assertTrue($drafts->every(fn (ReviewReplyDraft $draft): bool => ! preg_match('/\b(?:visit|experience|service|food|wait(?:ing|ed)?)\b/i', $draft->draft_text)));
            $this->assertTrue($drafts->every(fn (ReviewReplyDraft $draft): bool => ! str_contains($draft->draft_text, (string) $draft->review->reviewer_name)));
        }
    }

    public function test_regeneration_only_failing_quality_skips_published_and_manual_replies(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);

        $candidate = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::READY_TO_PUBLISH,
            'draft_text' => 'Greplio Cafe coffee is the coffee choice for coffee lovers.',
        ]);
        $published = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'published_at' => now(),
        ]);
        $manual = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::READY_TO_PUBLISH,
        ]);
        ReviewReplyDraftEvent::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_draft_id' => $manual->id,
            'review_id' => $manual->review_id,
            'event_type' => ReviewReplyDraftEventType::DRAFT_EDITED,
        ]);
        $notReady = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--only-failing-quality' => true,
        ])->assertSuccessful();

        $this->assertNotSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $candidate->fresh()->draft_text,
        );
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $published->fresh()->draft_text,
        );
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $manual->fresh()->draft_text,
        );
        /*
         * --only-failing-quality regenerates every draft whose quality is not
         * READY, which includes a NOT_READY draft; only the published reply and
         * the manually edited reply are skipped.
         */
        $this->assertNotSame(
            'Thank you for the wonderful feedback. We hope to welcome you back soon.',
            $notReady->fresh()->draft_text,
        );
    }

    public function test_coverage_audit_detects_missing_eligible_reply(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'review_text' => 'Great coffee.',
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);

        $this->artisan('greplio:audit-review-reply-coverage', [
            '--tenant' => $tenant->id,
        ])->expectsOutputToContain('Total Reviews: 1')
            ->expectsOutputToContain('Missing Suggestions: 1')
            ->expectsOutputToContain('unanswered review has no reply draft')
            ->assertSuccessful();
    }

    public function test_regeneration_only_missing_skips_answered_published_manual_and_blocked_rows(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $missing = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'review_text' => 'Great coffee.',
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);
        $answered = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'review_text' => 'Great coffee.',
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_reply_text' => 'Thanks.',
        ]);
        $published = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
        ]);
        $manual = $this->lowQualityDraft($tenant->id, $location->id);
        ReviewReplyDraftEvent::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_draft_id' => $manual->id,
            'review_id' => $manual->review_id,
            'event_type' => ReviewReplyDraftEventType::DRAFT_EDITED,
        ]);
        $blocked = $this->lowQualityDraft($tenant->id, $location->id, [
            'status' => ReviewReplyDraftStatus::REJECTED,
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--only-missing' => true,
        ])->expectsOutputToContain('Missing eligible reviews matched: 1')
            ->expectsOutputToContain('Reply drafts created: 1')
            ->assertSuccessful();

        $this->assertSame(1, ReviewReplyDraft::query()->where('review_id', $missing->id)->count());
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $answered->id)->count());
        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $published->fresh()->publish_status);
        $this->assertSame(
            1,
            ReviewReplyDraftEvent::query()
                ->where('review_reply_draft_id', $manual->id)
                ->where('event_type', ReviewReplyDraftEventType::DRAFT_EDITED)
                ->count(),
        );
        $this->assertSame(ReviewReplyDraftStatus::REJECTED, $blocked->fresh()->status);
    }

    public function test_regeneration_only_failed_selects_failed_eligible_reviews(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $failed = $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit');
        $notFailed = $this->lowQualityDraft($tenant->id, $location->id);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--only-failed' => true,
            '--dry-run' => true,
        ])->expectsOutputToContain("Review {$failed->review_id} selected: failed generation reason openai_429_rate_limit (retryable)")
            ->expectsOutputToContain("Review {$failed->review_id} skipped")
            ->expectsOutputToContain('Failed eligible drafts matched: 1')
            ->assertSuccessful();

        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $failed->fresh()->draft_text,
        );
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $notFailed->fresh()->draft_text,
        );
    }

    public function test_regeneration_only_failed_filters_by_failed_reason(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $rateLimit = $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit');
        $quota = $this->failedDraft($tenant->id, $location->id, 'openai_429_insufficient_quota');

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--only-failed' => true,
            '--failed-reason' => 'openai_429_rate_limit',
            '--dry-run' => true,
        ])->expectsOutputToContain("Review {$rateLimit->review_id} selected: failed generation reason openai_429_rate_limit (retryable)")
            ->doesntExpectOutputToContain("Review {$quota->review_id} selected")
            ->expectsOutputToContain('Failed eligible drafts matched: 1')
            ->assertSuccessful();
    }

    public function test_regeneration_only_failed_skips_answered_published_manual_and_blocked_reviews(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $candidate = $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit');
        $answered = $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit');
        $answered->review->update([
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_reply_text' => 'Thanks.',
        ]);
        $published = $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit', [
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
        ]);
        $manual = $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit');
        ReviewReplyDraftEvent::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_draft_id' => $manual->id,
            'review_id' => $manual->review_id,
            'event_type' => ReviewReplyDraftEventType::DRAFT_EDITED,
        ]);
        $blocked = $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit', [
            'status' => ReviewReplyDraftStatus::REJECTED,
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--only-failed' => true,
        ])->expectsOutputToContain('Failed eligible drafts matched: 1')
            ->expectsOutputToContain("Review {$candidate->review_id} fallback_saved")
            ->assertSuccessful();

        $this->assertNotSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $candidate->fresh()->draft_text,
        );
        $this->assertFalse($candidate->fresh()->metadata['ai_failed']);
        $this->assertNull($candidate->fresh()->metadata['failure_reason']);
        $this->assertSame('openai_429_rate_limit', $answered->fresh()->metadata['failure_reason']);
        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $published->fresh()->publish_status);
        $this->assertSame('openai_429_rate_limit', $manual->fresh()->metadata['failure_reason']);
        $this->assertSame(ReviewReplyDraftStatus::REJECTED, $blocked->fresh()->status);
    }

    public function test_all_eligible_dry_run_shows_source_without_writing(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => [
                'ai_attempted' => true,
                'fallback_used' => true,
                'generation_source' => 'fallback',
            ],
        ]);
        $originalText = $draft->draft_text;

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--all-eligible' => true,
            '--force' => true,
            '--dry-run' => true,
            '--review' => $draft->review_id,
        ])->expectsOutputToContain('fallback -> pending_live_generation')
            ->assertSuccessful();

        $draft->refresh();
        $this->assertSame($originalText, $draft->draft_text);
        $this->assertSame('fallback', $draft->generation_source);
    }

    public function test_overwrite_all_local_includes_published_and_manual_rows_without_google_calls(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $published = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'published_at' => now(),
            'external_publish_reference' => 'google-review-reply-123',
            'metadata' => ['generation_source' => 'ai', 'ai_attempted' => true],
        ]);
        $published->review->update([
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_reply_text' => 'Old public Google reply.',
        ]);
        $manual = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => ['generation_source' => 'manual'],
        ]);
        ReviewReplyDraftEvent::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_draft_id' => $manual->id,
            'review_id' => $manual->review_id,
            'event_type' => ReviewReplyDraftEventType::DRAFT_EDITED,
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--overwrite-all-local' => true,
            '--force' => true,
        ])
            ->expectsOutputToContain('total_overwritten: 2')
            ->expectsOutputToContain('google_api_calls: 0')
            ->assertSuccessful();

        $this->assertNotSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $published->fresh()->draft_text,
        );
        $this->assertSame('fallback', $manual->fresh()->generation_source);
        Http::assertNothingSent();
    }

    public function test_overwrite_all_local_dry_run_writes_nothing_and_shows_preview(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id, [
            'status' => ReviewReplyDraftStatus::APPROVED,
            'metadata' => ['generation_source' => 'ai', 'ai_attempted' => true],
        ]);
        $originalText = $draft->draft_text;
        $originalUpdatedAt = $draft->updated_at;

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--overwrite-all-local' => true,
            '--force' => true,
            '--dry-run' => true,
        ])->expectsOutputToContain('dry-run overwrite')
            ->expectsOutputToContain('old_status:')
            ->expectsOutputToContain('would_overwrite: yes')
            ->expectsOutputToContain('google_api_calls: 0')
            ->assertSuccessful();

        $draft->refresh();
        $this->assertSame($originalText, $draft->draft_text);
        $this->assertEquals($originalUpdatedAt, $draft->updated_at);
        $this->assertSame(ReviewReplyDraftStatus::APPROVED, $draft->status);
        $this->assertSame('ai', $draft->generation_source);
    }

    public function test_overwrite_all_local_regenerates_published_rows_by_default(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $published = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'published_at' => now(),
            'metadata' => ['generation_source' => 'ai', 'ai_attempted' => true],
        ]);
        $published->review->update([
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_reply_text' => 'Old public Google reply.',
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--overwrite-all-local' => true,
            '--force' => true,
        ])
            ->expectsOutputToContain('total_overwritten: 1')
            ->assertSuccessful();

        $this->assertNotSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $published->fresh()->draft_text,
        );
        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $published->fresh()->publish_status);
        $this->assertSame('Old public Google reply.', $published->review->fresh()->owner_reply_text);
    }

    public function test_overwrite_all_local_include_published_regenerates_published_rows(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $published = $this->lowQualityDraft($tenant->id, $location->id, [
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'published_at' => now(),
            'external_publish_reference' => 'google-review-reply-456',
            'metadata' => ['generation_source' => 'ai', 'ai_attempted' => true],
        ]);
        $published->review->update([
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_reply_text' => 'Old public Google reply.',
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--overwrite-all-local' => true,
            '--include-published' => true,
            '--force' => true,
        ])->expectsOutputToContain('total_overwritten: 1')
            ->assertSuccessful();

        $this->assertNotSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $published->fresh()->draft_text,
        );
        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $published->fresh()->publish_status);
        $this->assertSame('google-review-reply-456', $published->fresh()->external_publish_reference);
        $this->assertSame('Old public Google reply.', $published->review->fresh()->owner_reply_text);
    }

    public function test_overwrite_all_local_preserves_old_text_in_history(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id, [
            'draft_text' => 'Old local draft text.',
            'metadata' => ['generation_source' => 'ai', 'ai_attempted' => true],
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--overwrite-all-local' => true,
            '--force' => true,
            '--review' => $draft->review_id,
        ])->expectsOutputToContain('total_overwritten: 1')
            ->expectsOutputToContain('google_api_calls: 0')
            ->assertSuccessful();

        $event = ReviewReplyDraftEvent::query()
            ->where('review_reply_draft_id', $draft->id)
            ->where('event_type', ReviewReplyDraftEventType::DRAFT_REGENERATED)
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('Old local draft text.', $event->metadata['previous_draft_text']);
        $this->assertSame($draft->fresh()->draft_text, $event->metadata['new_draft_text']);
        $this->assertSame('ai', $event->metadata['previous_generation_source']);
        $this->assertSame('fallback', $event->metadata['new_generation_source']);
    }

    public function test_source_filters_regenerate_fallback_and_unknown_rows(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $fallback = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => [
                'ai_attempted' => true,
                'fallback_used' => true,
                'generation_source' => 'fallback',
            ],
        ]);
        $unknown = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => [
                'ai_attempted' => true,
            ],
        ]);
        $ai = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => [
                'ai_attempted' => true,
                'fallback_used' => false,
                'generation_source' => 'ai',
            ],
        ]);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--only-fallback' => true,
        ])->expectsOutputToContain('All eligible reviews matched: 1')
            ->assertSuccessful();

        $this->assertNotSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $fallback->fresh()->draft_text,
        );
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $unknown->fresh()->draft_text,
        );
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $ai->fresh()->draft_text,
        );

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--only-unknown' => true,
            '--force' => true,
        ])->expectsOutputToContain('unknown -> fallback')
            ->expectsOutputToContain('unknown_source_cleaned: 1')
            ->assertSuccessful();

        $this->assertSame('fallback', $unknown->fresh()->generation_source);
    }

    public function test_force_regenerates_existing_generated_suggestions(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => [
                'ai_attempted' => true,
                'fallback_used' => false,
                'generation_source' => 'ai',
            ],
        ]);
        $originalText = $draft->draft_text;

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--all-eligible' => true,
            '--review' => $draft->review_id,
        ])->expectsOutputToContain('existing generated suggestion requires --force')
            ->assertSuccessful();

        $this->assertSame($originalText, $draft->fresh()->draft_text);

        $this->artisan('greplio:regenerate-review-replies', [
            '--tenant' => $tenant->id,
            '--all-eligible' => true,
            '--force' => true,
            '--review' => $draft->review_id,
        ])->expectsOutputToContain('ai -> fallback')
            ->expectsOutputToContain('fallback_saved:')
            ->assertSuccessful();

        $this->assertNotSame($originalText, $draft->fresh()->draft_text);
        $this->assertSame('fallback', $draft->fresh()->generation_source);
    }

    public function test_coverage_audit_does_not_count_saved_fallback_as_failure(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $this->failedDraft($tenant->id, $location->id, 'openai_429_rate_limit');
        $this->failedDraft($tenant->id, $location->id, 'openai_429_insufficient_quota');

        $this->artisan('greplio:audit-review-reply-coverage', [
            '--tenant' => $tenant->id,
        ])->expectsOutputToContain('Ready Suggestions: 2')
            ->expectsOutputToContain('Generation Failures: 0')
            ->assertSuccessful();
    }

    private function lowQualityDraft(int $tenantId, int $locationId, array $draftOverrides = []): ReviewReplyDraft
    {
        $review = Review::factory()->create([
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'rating' => 5,
            'review_text' => 'Great coffee and service.',
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);
        $analysis = ReviewAnalysisResult::factory()->create([
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'review_id' => $review->id,
            'sentiment' => 'positive',
            'risk_level' => 'none',
            'risk_score' => 5,
            'reply_needed' => true,
            'topics' => ['service'],
            'praise_categories' => ['service'],
            'complaint_categories' => [],
        ]);

        return ReviewReplyDraft::factory()->create(array_merge([
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'review_id' => $review->id,
            'review_analysis_result_id' => $analysis->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => "Thank you for the kind review. We're glad you enjoyed your experience.",
            'source' => 'openai',
            'generator_slug' => 'openai',
            'metadata' => [
                'ai_attempted' => true,
            ],
        ], $draftOverrides));
    }

    private function failedDraft(int $tenantId, int $locationId, string $reason, array $draftOverrides = []): ReviewReplyDraft
    {
        return $this->lowQualityDraft($tenantId, $locationId, array_merge([
            'source' => 'rule_based',
            'generator_slug' => 'rule_based',
            'metadata' => [
                'ai_attempted' => true,
                'ai_failed' => true,
                'fallback_used' => true,
                'failure_reason' => $reason,
            ],
        ], $draftOverrides));
    }

    public function test_audit_command_handles_published_rows_without_crashing(): void
    {
        config()->set('services.greplio.openai_reply_model', 'gpt-5.6-terra');
        config()->set('services.greplio.openai_reply_reasoning_effort', 'low');
        config()->set('services.greplio.openai_reply_max_output_tokens', null);
        config()->set('services.greplio.ai_reply_max_length', null);
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);

        $published = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => ['generation_source' => 'ai', 'provider_attempted' => true, 'provider_succeeded' => true],
        ]);
        $published->review->update([
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you for visiting!',
        ]);

        $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => ['generation_source' => 'ai', 'provider_attempted' => true, 'provider_succeeded' => true],
        ]);

        $this->artisan('greplio:audit-review-reply-quality', [
            '--tenant' => $tenant->id,
            '--limit' => 10,
        ])->expectsOutputToContain('Total replies: 2')
            ->expectsOutputToContain('A count: 2')
            ->expectsOutputToContain('Published count: 1')
            ->assertSuccessful();
    }

    public function test_generation_source_label_never_returns_published(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Greplio Cafe',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id, [
            'metadata' => ['generation_source' => 'ai', 'provider_attempted' => true, 'provider_succeeded' => true],
        ]);
        $draft->review->update([
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you!',
        ]);

        $this->assertNotSame('Published', $draft->fresh()->generation_source_label);
        $this->assertContains($draft->fresh()->generation_source_label, ['A', 'F', 'M', 'U']);
        $this->assertSame('Already replied on Google', $draft->fresh()->replyStatusLabel());
    }

    public function test_business_name_rooftop_does_not_trigger_invented_view(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop Bars NYC',
        ]);
        $draft = $this->lowQualityDraft($tenant->id, $location->id, [
            'draft_text' => 'Thank you for visiting Rooftop Bars NYC!',
            'metadata' => ['text_used_for_reply' => 'Food really good, nice place!'],
        ]);

        $this->artisan('greplio:audit-review-reply-quality', ['--tenant' => $tenant->id])
            ->doesntExpectOutputToContain('review_id='.$draft->review_id.' | problem=possible_invented_detail:view')
            ->assertSuccessful();
    }

    public function test_great_view_still_requires_grounding_when_not_in_review_or_aspects(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Downtown Bistro',
        ]);
        $inventedView = $this->lowQualityDraft($tenant->id, $location->id, [
            'draft_text' => 'We are glad you enjoyed the great view!',
            'metadata' => ['text_used_for_reply' => 'Food really good, nice place!'],
        ]);

        $this->artisan('greplio:audit-review-reply-quality', ['--tenant' => $tenant->id])
            ->expectsOutputToContain('review_id='.$inventedView->review_id.' | problem=possible_invented_detail:view')
            ->assertSuccessful();
    }
}
