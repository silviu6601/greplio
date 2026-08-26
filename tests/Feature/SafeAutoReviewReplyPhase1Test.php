<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\ReviewReplyAutomationMode;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\ReviewReplyAutomationEligibilityService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class SafeAutoReviewReplyPhase1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
    }

    public function test_location_monitoring_setting_defaults_to_manual_only(): void
    {
        $setting = LocationMonitoringSetting::factory()->create();

        $this->assertSame(ReviewReplyAutomationMode::MANUAL_ONLY, $setting->review_reply_mode);
    }

    public function test_automatic_publish_star_default_is_all_stars(): void
    {
        $setting = LocationMonitoringSetting::factory()->create();

        $this->assertSame([1, 2, 3, 4, 5], $setting->auto_safe_only_ratings);
    }

    public function test_approval_request_star_default_is_all_stars(): void
    {
        $setting = LocationMonitoringSetting::factory()->create();

        $this->assertSame([1, 2, 3, 4, 5], $setting->approval_required_ratings);
    }

    public function test_magic_link_star_default_is_all_stars(): void
    {
        $setting = LocationMonitoringSetting::factory()->create();

        $this->assertSame([1, 2, 3, 4, 5], $setting->magic_link_ratings);
    }

    public function test_location_monitoring_setting_can_enable_auto_safe_only_and_is_location_scoped(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $settingA = LocationMonitoringSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'review_reply_mode' => ReviewReplyAutomationMode::AUTO_SAFE_ONLY,
        ]);
        $settingB = LocationMonitoringSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationB->id,
        ]);

        $this->assertSame(ReviewReplyAutomationMode::AUTO_SAFE_ONLY, $settingA->review_reply_mode);
        $this->assertSame(ReviewReplyAutomationMode::MANUAL_ONLY, $settingB->review_reply_mode);
        $this->assertSame($locationA->id, $settingA->location_id);
        $this->assertSame($locationB->id, $settingB->location_id);
    }

    public function test_eligibility_accepts_connected_five_star_google_ready_review_with_exact_mapping(): void
    {
        $context = $this->createEligibleReview(5);

        $result = app(ReviewReplyAutomationEligibilityService::class)->evaluate($context['review']);

        $this->assertTrue($result['eligible']);
        $this->assertSame([], $result['reasons']);
        $this->assertSame('exact', $result['bundle_mapping_status']);
        $this->assertSame('connected', $result['bundle_connection_status']);
    }

    public function test_eligibility_accepts_all_default_auto_publish_stars(): void
    {
        foreach ([1, 2, 3, 4, 5] as $rating) {
            $context = $this->createEligibleReview($rating);

            $result = app(ReviewReplyAutomationEligibilityService::class)->evaluate($context['review']);

            $this->assertTrue($result['eligible'], "Rating {$rating} should be eligible by default.");
            $this->assertSame([], $result['reasons']);
        }
    }

    public function test_eligibility_respects_custom_auto_publish_star_list(): void
    {
        foreach ([2, 3] as $rating) {
            $context = $this->createEligibleReview($rating);
            $context['setting']->update(['auto_safe_only_ratings' => [2, 3]]);

            $result = app(ReviewReplyAutomationEligibilityService::class)->evaluate($context['review']);

            $this->assertTrue($result['eligible'], "Rating {$rating} should be eligible when configured.");
        }

        $blocked = $this->createEligibleReview(5);
        $blocked['setting']->update(['auto_safe_only_ratings' => [2, 3]]);

        $result = app(ReviewReplyAutomationEligibilityService::class)->evaluate($blocked['review']);

        $this->assertFalse($result['eligible']);
        $this->assertStringContainsString('rating', implode(' ', $result['reasons']));
    }

    public function test_eligibility_rejects_risk_and_reportable_reviews(): void
    {
        $context = $this->createEligibleReview(5);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $context['review']->tenant_id,
            'location_id' => $context['review']->location_id,
            'review_id' => $context['review']->id,
            'status' => 'open',
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $context['review']->tenant_id,
            'location_id' => $context['review']->location_id,
            'review_id' => $context['review']->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
        ]);

        $result = app(ReviewReplyAutomationEligibilityService::class)->evaluate($context['review']);

        $this->assertFalse($result['eligible']);
        $this->assertTrue($result['risk_reported']);
        $this->assertSame(ReviewReportabilityStatus::LIKELY_REPORTABLE, $result['reportable_status']);
    }

    public function test_eligibility_rejects_published_missing_draft_unsafe_draft_and_unmapped_review(): void
    {
        $published = $this->createEligibleReview(5);
        $published['review']->update([
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_reply_text' => 'Already replied.',
        ]);
        $this->assertFalse(app(ReviewReplyAutomationEligibilityService::class)->evaluate($published['review'])['eligible']);

        $missingDraft = $this->createEligibleReview(5);
        $missingDraft['draft']->delete();
        $this->assertFalse(app(ReviewReplyAutomationEligibilityService::class)->evaluate($missingDraft['review'])['eligible']);

        $unsafeDraft = $this->createEligibleReview(5);
        $unsafeDraft['draft']->update(['draft_text' => 'Too short']);
        $this->assertFalse(app(ReviewReplyAutomationEligibilityService::class)->evaluate($unsafeDraft['review'])['eligible']);

        $unmapped = $this->createEligibleReview(5);
        ReviewProviderMapping::query()->where('greplio_review_id', $unmapped['review']->id)->delete();
        $this->assertFalse(app(ReviewReplyAutomationEligibilityService::class)->evaluate($unmapped['review'])['eligible']);
    }

    public function test_eligibility_requires_connection_and_auto_mode_enabled(): void
    {
        $disconnected = $this->createEligibleReview(5);
        LocationSocialDestination::query()->where('location_id', $disconnected['location']->id)->delete();
        $this->assertFalse(app(ReviewReplyAutomationEligibilityService::class)->evaluate($disconnected['review'])['eligible']);

        $manualOnly = $this->createEligibleReview(5);
        $manualOnly['setting']->update(['review_reply_mode' => ReviewReplyAutomationMode::MANUAL_ONLY]);
        $this->assertFalse(app(ReviewReplyAutomationEligibilityService::class)->evaluate($manualOnly['review'])['eligible']);
    }

    public function test_command_dry_run_does_not_call_bundle_write_endpoint(): void
    {
        $context = $this->createEligibleReview(5);
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:auto-reply-safe-google-reviews', [
            '--dry-run' => true,
            '--location-id' => $context['location']->id,
            '--limit' => 1,
        ])->assertSuccessful();

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/reply'));
    }

    public function test_command_execute_requires_env_flag(): void
    {
        $context = $this->createEligibleReview(5);
        Http::preventStrayRequests();
        Http::fake();

        putenv('GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN=false');

        $this->artisan('greplio:auto-reply-safe-google-reviews', [
            '--execute' => true,
            '--location-id' => $context['location']->id,
            '--limit' => 1,
        ])->assertFailed();

        putenv('GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN');
    }

    public function test_command_execute_posts_one_reply_and_marks_published(): void
    {
        $context = $this->createEligibleReview(5);
        $bundleReviewId = $context['mapping']->provider_review_id;
        $replyText = $context['draft']->draft_text;
        $noReply = $this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE');
        $withReply = $this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE', $replyText);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$bundleReviewId.'*' => Http::sequence()
                ->push($noReply, 200)
                ->push($withReply, 200)
                ->push($withReply, 200),
        ]);
        Mail::fake();

        putenv('GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN=true');

        $this->artisan('greplio:auto-reply-safe-google-reviews', [
            '--execute' => true,
            '--location-id' => $context['location']->id,
            '--limit' => 1,
        ])->assertSuccessful();

        putenv('GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN');

        $this->assertSame(true, (bool) $context['review']->refresh()->has_owner_answer);
        $this->assertSame(true, (bool) $context['review']->refresh()->is_answered);
        $this->assertSame($replyText, $context['review']->refresh()->owner_reply_text);
        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $context['draft']->refresh()->publish_status);

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
        Mail::assertNothingSent();
    }

    public function test_command_rerun_does_not_duplicate_reply(): void
    {
        $context = $this->createEligibleReview(5);
        $bundleReviewId = $context['mapping']->provider_review_id;
        $replyText = $context['draft']->draft_text;
        $withReply = $this->bundleReview($bundleReviewId, $context['review']->external_review_id, 'FIVE', $replyText);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$bundleReviewId.'*' => Http::response($withReply, 200),
        ]);
        Mail::fake();

        $context['review']->update([
            'owner_reply_text' => $replyText,
            'owner_answer' => $replyText,
            'has_owner_answer' => true,
            'is_answered' => true,
        ]);
        $context['draft']->update(['publish_status' => ReviewReplyPublishStatus::PUBLISHED]);

        putenv('GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN=true');

        $this->artisan('greplio:auto-reply-safe-google-reviews', [
            '--execute' => true,
            '--location-id' => $context['location']->id,
            '--limit' => 1,
        ])->assertSuccessful();

        putenv('GREPLIO_ALLOW_AUTO_REVIEW_REPLY_RUN');

        Http::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function createEligibleReview(int $rating): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Dental Clinic Demo Postify',
        ]);
        $setting = LocationMonitoringSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_reply_mode' => ReviewReplyAutomationMode::AUTO_SAFE_ONLY,
        ]);
        $teamId = 'team_'.fake()->unique()->uuid();
        $accountId = 'sa_'.fake()->unique()->uuid();
        $channelId = 'accounts/113955601912219533478/locations/'.(5000000 + $location->id);
        $this->createBinding($location, $teamId, $accountId, $channelId);

        $externalReviewId = 'accounts/113955601912219533478/locations/5052982974503891187/reviews/'.fake()->uuid();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_review_id' => $externalReviewId,
            'reviewer_name' => 'Demo Reviewer',
            'review_text' => 'Great demo experience. Thank you!',
            'rating' => $rating,
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);
        $draft = ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'draft_text' => 'Thank you for your kind review. We appreciate you taking the time to share your experience.',
            'status' => ReviewReplyDraftStatus::APPROVED,
            'publish_status' => ReviewReplyPublishStatus::READY_TO_PUBLISH,
        ]);
        $mapping = ReviewProviderMapping::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'greplio_review_id' => $review->id,
            'provider' => 'bundlesocial',
            'provider_team_id' => $teamId,
            'provider_social_account_id' => $accountId,
            'provider_review_id' => 'bundle_review_'.fake()->uuid(),
            'external_review_id' => $externalReviewId,
            'external_destination_id' => $channelId,
            'verification_method' => 'EXACT',
            'verified_at' => now(),
            'status' => 'eligible',
            'metadata' => ['source' => 'test'],
        ]);

        return [
            'tenant' => $tenant,
            'location' => $location,
            'setting' => $setting,
            'review' => $review,
            'draft' => $draft,
            'mapping' => $mapping,
            'team_id' => $teamId,
            'channel_id' => $channelId,
        ];
    }

    private function createBinding(Location $location, string $teamId, string $accountId, string $channelId): void
    {
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio - '.$location->name,
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => $accountId,
            'selected_channel_id' => $channelId,
            'status' => SocialConnectionStatus::CONNECTED,
            'last_reconciled_at' => now(),
        ]);
        $destination = SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
            'external_destination_id' => $channelId,
            'name' => $location->name,
            'address' => 'Test address',
            'destination_identity_hash' => hash('sha256', $channelId),
            'status' => 'discovered',
            'last_seen_at' => now(),
        ]);
        LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bundleReview(string $id, string $externalReviewId, string $starRating, ?string $replyComment = null): array
    {
        return [
            'id' => $id,
            'externalReviewId' => $externalReviewId,
            'starRating' => $starRating,
            'reviewReplyComment' => $replyComment,
        ];
    }
}
