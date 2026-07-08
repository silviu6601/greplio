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

    public function test_audit_command_reports_failures_without_writing_changes(): void
    {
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
        ])->expectsOutputToContain('Total checked: 1')
            ->expectsOutputToContain('Failed: 1')
            ->expectsOutputToContain('Average score:')
            ->expectsOutputToContain('generic_stale_template')
            ->assertSuccessful();

        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
            $draft->fresh()->draft_text,
        );
        $this->assertEquals($originalUpdatedAt, $draft->fresh()->updated_at);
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
        $this->assertSame(
            "Thank you for the kind review. We're glad you enjoyed your experience.",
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
            'source' => 'openai_v2',
            'generator_slug' => 'openai_v2',
            'metadata' => [
                'ai_attempted' => true,
            ],
        ], $draftOverrides));
    }
}
