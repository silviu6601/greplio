<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewAnalysisSource;
use App\Services\Greplio\ReviewIntelligenceService;

class ReviewIntelligenceServiceTest extends FeatureTest
{
    public function test_creates_review_analysis_result_from_review_analysis_source(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Excellent service and friendly staff.',
            'rating_value' => 5,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you for visiting.',
        ]);

        $result = app(ReviewIntelligenceService::class)->analyze($source);

        $this->assertModelExists($result);
        $this->assertSame($source->tenant_id, $result->tenant_id);
        $this->assertSame($source->location_id, $result->location_id);
        $this->assertSame($source->review_id, $result->review_id);
        $this->assertSame($source->id, $result->review_analysis_source_id);
        $this->assertSame('v1', $result->analysis_version);
    }

    public function test_high_rating_positive_review_becomes_positive_with_low_risk(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Excellent service, friendly staff, and quick booking.',
            'rating_value' => 5,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you for the kind words. We appreciate your visit and hope to see you again.',
        ]);

        $result = app(ReviewIntelligenceService::class)->analyze($source);

        $this->assertSame('positive', $result->sentiment);
        $this->assertSame(5, $result->risk_score);
        $this->assertSame('none', $result->risk_level);
        $this->assertFalse($result->reply_needed);
        $this->assertContains('staff', $result->topics);
        $this->assertContains('booking', $result->topics);
    }

    public function test_one_star_complaint_becomes_negative_high_or_critical_risk_and_reply_needed(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Worst service. Food poisoning, rude manager, and I want a refund. Never again.',
            'rating_value' => 1,
            'has_owner_answer' => false,
        ]);

        $result = app(ReviewIntelligenceService::class)->analyze($source);

        $this->assertSame('negative', $result->sentiment);
        $this->assertGreaterThanOrEqual(80, $result->risk_score);
        $this->assertSame('critical', $result->risk_level);
        $this->assertTrue($result->reply_needed);
        $this->assertSame('escalate_to_manager', $result->recommended_action);
        $this->assertContains('safety', $result->complaint_categories);
        $this->assertContains('service', $result->complaint_categories);
    }

    public function test_unanswered_review_sets_reply_needed_true(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Helpful team.',
            'rating_value' => 4,
            'has_owner_answer' => false,
        ]);

        $result = app(ReviewIntelligenceService::class)->analyze($source);

        $this->assertTrue($result->reply_needed);
        $this->assertSame('none', $result->owner_reply_quality);
        $this->assertSame('draft_reply', $result->recommended_action);
    }

    public function test_owner_answer_changes_owner_reply_quality(): void
    {
        $weak = app(ReviewIntelligenceService::class)->analyze($this->analysisSource([
            'review_text' => 'Service was slow.',
            'rating_value' => 3,
            'has_owner_answer' => true,
            'owner_answer' => 'Thanks.',
        ]));

        $strong = app(ReviewIntelligenceService::class)->analyze($this->analysisSource([
            'review_text' => 'Service was slow.',
            'rating_value' => 3,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you for sharing this concern. We are sorry about the wait and our manager will follow up to address it.',
        ]));

        $this->assertSame('weak', $weak->owner_reply_quality);
        $this->assertSame('strong', $strong->owner_reply_quality);
    }

    public function test_review_highlights_are_copied_and_influence_topics_and_categories(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Mixed visit overall.',
            'rating_value' => 3,
            'has_owner_answer' => false,
            'review_highlights' => [
                [
                    'feature' => 'quick service',
                    'assessment' => 'positive',
                    'items' => ['friendly staff'],
                ],
                [
                    'feature' => 'loud music',
                    'assessment' => 'negative',
                    'items' => ['wait was too long'],
                ],
            ],
        ]);

        $result = app(ReviewIntelligenceService::class)->analyze($source);

        $this->assertSame($source->input_json['review_highlights'], $result->review_highlights);
        $this->assertSame('mixed', $result->sentiment);
        $this->assertContains('staff', $result->topics);
        $this->assertContains('wait_time', $result->topics);
        $this->assertContains('staff', $result->praise_categories);
        $this->assertContains('wait_time', $result->complaint_categories);
    }

    public function test_profile_fields_are_not_required_or_copied_into_analysis_result(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Great staff.',
            'rating_value' => 5,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you for visiting.',
            'profile_url' => 'https://profiles.example/private',
            'profile_image_url' => 'https://images.example/private.jpg',
        ]);

        $result = app(ReviewIntelligenceService::class)->analyze($source);
        $resultAttributes = $result->getAttributes();

        $this->assertArrayNotHasKey('profile_url', $resultAttributes);
        $this->assertArrayNotHasKey('profile_image_url', $resultAttributes);
        $this->assertStringNotContainsString('profiles.example', (string) $result->summary);
        $this->assertStringNotContainsString('images.example', (string) $result->summary);
    }

    public function test_review_text_language_wins_over_conflicting_original_language_hint(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Mâncarea a fost foarte bună și servirea atentă.',
            'original_language' => 'en',
            'rating_value' => 5,
            'has_owner_answer' => false,
        ]);

        $result = app(ReviewIntelligenceService::class)->analyze($source);

        $this->assertSame('ro', $result->detected_language);
    }

    public function test_command_analyzes_pending_sources(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Excellent service.',
            'rating_value' => 5,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you for visiting.',
        ]);

        $this->artisan('greplio:analyze-reviews', [
            '--tenant-id' => $source->tenant_id,
        ])->expectsOutput('Review analysis sources analyzed: 1')
            ->expectsOutput('Review analysis sources skipped: 0')
            ->assertSuccessful();

        $this->assertSame(1, ReviewAnalysisResult::query()->where('review_id', $source->review_id)->count());
    }

    public function test_command_respects_tenant_location_and_review_filters(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Excellent service.',
            'rating_value' => 5,
        ]);
        $otherTenantSource = $this->analysisSource([
            'review_text' => 'Worst service.',
            'rating_value' => 1,
        ]);

        $this->artisan('greplio:analyze-reviews', [
            '--tenant-id' => $source->tenant_id,
            '--location-id' => $source->location_id,
            '--review-id' => $source->review_id,
        ])->assertSuccessful();

        $this->assertSame(1, ReviewAnalysisResult::query()->where('review_id', $source->review_id)->count());
        $this->assertSame(0, ReviewAnalysisResult::query()->where('review_id', $otherTenantSource->review_id)->count());
    }

    public function test_command_dry_run_does_not_write(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Excellent service.',
            'rating_value' => 5,
        ]);

        $this->artisan('greplio:analyze-reviews', [
            '--tenant-id' => $source->tenant_id,
            '--dry-run' => true,
        ])->expectsOutput('Review analysis sources analyzed: 1')
            ->assertSuccessful();

        $this->assertSame(0, ReviewAnalysisResult::query()->where('review_id', $source->review_id)->count());
    }

    public function test_command_force_reanalyzes_existing_result(): void
    {
        $source = $this->analysisSource([
            'review_text' => 'Excellent service.',
            'rating_value' => 5,
        ]);
        app(ReviewIntelligenceService::class)->analyze($source);

        $source->update([
            'input_json' => array_merge($source->input_json, [
                'review_text' => 'Worst service and food poisoning.',
                'rating_value' => 1,
            ]),
        ]);

        $this->artisan('greplio:analyze-reviews', [
            '--tenant-id' => $source->tenant_id,
        ])->expectsOutput('Review analysis sources analyzed: 0')
            ->expectsOutput('Review analysis sources skipped: 1')
            ->assertSuccessful();

        $this->assertSame('positive', ReviewAnalysisResult::query()->where('review_id', $source->review_id)->firstOrFail()->sentiment);

        $this->artisan('greplio:analyze-reviews', [
            '--tenant-id' => $source->tenant_id,
            '--force' => true,
        ])->expectsOutput('Review analysis sources analyzed: 1')
            ->assertSuccessful();

        $result = ReviewAnalysisResult::query()->where('review_id', $source->review_id)->firstOrFail();

        $this->assertSame('negative', $result->sentiment);
        $this->assertSame('critical', $result->risk_level);
    }

    public function test_raw_provider_json_is_not_declared_on_normal_review_table_ui(): void
    {
        $resourceSource = file_get_contents((new \ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertStringNotContainsString("TextColumn::make('raw_payload')", $resourceSource);
        $this->assertStringNotContainsString('ProviderRawPayload', $resourceSource);
        $this->assertStringNotContainsString('payload_json', $resourceSource);
        $this->assertStringNotContainsString('profile_url', $resourceSource);
        $this->assertStringNotContainsString('profile_image_url', $resourceSource);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function analysisSource(array $input): ReviewAnalysisSource
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $input['rating_value'] ?? 5,
            'review_text' => $input['review_text'] ?? null,
            'owner_answer' => $input['owner_answer'] ?? null,
            'has_owner_answer' => $input['has_owner_answer'] ?? false,
        ]);

        return ReviewAnalysisSource::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'input_json' => array_merge([
                'review_text' => null,
                'original_review_text' => null,
                'original_language' => 'en',
                'rating_value' => null,
                'rating_max' => 5,
                'reviewed_at' => now()->toISOString(),
                'owner_answer' => null,
                'original_owner_answer' => null,
                'owner_answered_at' => null,
                'has_owner_answer' => false,
                'local_guide' => null,
                'reviewer_reviews_count' => null,
                'reviewer_photos_count' => null,
                'images_count' => 0,
                'review_highlights' => [],
                'business_title' => 'Synthetic Location',
                'business_sub_title' => 'Synthetic category',
                'cid' => '1234567890',
                'place_id' => 'place-synthetic',
            ], $input),
        ]);
    }
}
