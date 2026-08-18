<?php

namespace Tests\Feature\Console\Commands;

use App\Console\Commands\GreplioBundleTestGbpReviewReplyCommand;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\FeatureTest;

class GreplioBundleTestGbpReviewReplyCommandTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['env'] = 'testing';
        putenv('APP_ENV=testing');
        $_ENV['APP_ENV'] = 'testing';
        $this->setRealReplyAllowed(false);

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';
        putenv('APP_ENV=testing');
        $_ENV['APP_ENV'] = 'testing';
        $this->setRealReplyAllowed(false);

        parent::tearDown();
    }

    public function test_command_refuses_production(): void
    {
        $this->app['env'] = 'production';
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply')
            ->expectsOutputToContain('refuses to run in production')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_real_reply_and_delete_are_blocked_without_flag(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--real-reply' => true,
            '--team-id' => 'team_no_flag',
        ])
            ->expectsOutputToContain('GREPLIO_ALLOW_REAL_GBP_REVIEW_REPLY_TEST')
            ->assertFailed();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--delete-reply' => true,
            '--team-id' => 'team_no_flag',
        ])
            ->expectsOutputToContain('GREPLIO_ALLOW_REAL_GBP_REVIEW_REPLY_TEST')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_dry_run_makes_no_http_call(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--dry-run' => true,
            '--team-id' => 'team_dry_run',
        ])
            ->expectsOutputToContain('dry_run')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_command_does_not_print_api_key(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--dry-run' => true,
            '--team-id' => 'team_secret',
        ])
            ->doesntExpectOutputToContain('super-secret-test-key')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_missing_api_key_fails_safely(): void
    {
        config()->set('services.bundle_social.api_key', '');
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--import-reviews' => true,
            '--team-id' => 'team_no_key',
        ])
            ->expectsOutputToContain('not fully configured')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_missing_team_id_fails_safely(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--list-reviews' => true,
        ])
            ->expectsOutputToContain('--team-id')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_missing_bundle_review_id_fails_safely_for_real_reply(): void
    {
        $this->setRealReplyAllowed(true);
        $target = $this->createVerifiedTarget();
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--real-reply' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
        ])
            ->expectsOutputToContain('--bundle-review-id')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_import_reviews_uses_bundle_endpoint_only(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/import' => Http::response([
                'id' => 'import_1',
                'teamId' => 'team_import',
                'socialAccountId' => 'sa_import',
                'requestedCount' => 100,
                'status' => 'PENDING',
                'reviewsImported' => 0,
            ]),
        ]);

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--import-reviews' => true,
            '--team-id' => 'team_import',
        ])
            ->expectsOutputToContain('import_1')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.bundle.social.test/api/v1/misc/google-business/reviews/import'
            && $request->method() === 'POST'
            && $request->data()['teamId'] === 'team_import'
            && $request->data()['count'] === 100);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
    }

    public function test_list_reviews_uses_bundle_endpoint_only(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews*' => Http::response([
                'reviews' => [
                    [
                        'id' => 'bundle_review_1',
                        'externalReviewId' => 'accounts/1/locations/2/reviews/3',
                        'starRating' => 'FIVE',
                        'reviewReplyComment' => null,
                        'comment' => 'Demo review text.',
                    ],
                ],
                'total' => 1,
                'limit' => 100,
                'remainingCapacity' => 99,
            ]),
        ]);

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--list-reviews' => true,
            '--team-id' => 'team_list',
        ])
            ->expectsOutputToContain('bundle_review_1')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'https://api.bundle.social.test/api/v1/misc/google-business/reviews')
            && ! str_contains($request->url(), '/reviews/')
            && $request->method() === 'GET'
            && $request->data()['teamId'] === 'team_list');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
    }

    public function test_safe_review_output_includes_rating_and_owner_reply_state(): void
    {
        $command = new GreplioBundleTestGbpReviewReplyCommand;
        $method = new \ReflectionMethod($command, 'safeReview');

        $result = $method->invoke($command, $this->bundleReview(
            'review_safe_output',
            'accounts/1/locations/2/reviews/output',
            'FIVE',
            'Existing reply.',
        ));

        $this->assertSame(5, $result['rating_int']);
        $this->assertSame('FIVE', $result['star_rating']);
        $this->assertTrue($result['has_owner_reply']);
    }

    public function test_create_reply_uses_bundle_endpoint_only(): void
    {
        $this->setRealReplyAllowed(true);
        $target = $this->createVerifiedTarget();
        $reviewId = 'bundle_review_reply_1';
        $externalReviewId = 'accounts/1/locations/2/reviews/reply-1';
        $safeReview = $this->bundleReview($reviewId, $externalReviewId, 'FIVE');
        $replyReview = $this->bundleReview($reviewId, $externalReviewId, 'FIVE', 'Thank you for sharing your feedback. We appreciate you taking the time to review our demo profile.');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::sequence()
                ->push($safeReview, 200)
                ->push($replyReview, 200)
                ->push($replyReview, 200),
        ]);
        Mail::fake();

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--real-reply' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
            '--bundle-review-id' => $reviewId,
        ])
            ->expectsOutputToContain($reviewId)
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'/reply'
            && $request->method() === 'PUT'
            && $request->data()['teamId'] === $target['team_id']
            && $request->data()['comment'] === 'Thank you for sharing your feedback. We appreciate you taking the time to review our demo profile.');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
        Mail::assertNothingSent();
    }

    public function test_delete_reply_uses_bundle_endpoint_only(): void
    {
        $this->setRealReplyAllowed(true);
        $target = $this->createVerifiedTarget();
        $reviewId = 'bundle_review_delete_1';
        $externalReviewId = 'accounts/1/locations/2/reviews/delete-1';
        $withReply = $this->bundleReview($reviewId, $externalReviewId, 'FIVE', 'Existing owner reply.');
        $withoutReply = $this->bundleReview($reviewId, $externalReviewId, 'FIVE');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::sequence()
                ->push($withReply, 200)
                ->push($withoutReply, 200)
                ->push($withoutReply, 200),
        ]);

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--delete-reply' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
            '--bundle-review-id' => $reviewId,
        ])
            ->expectsOutputToContain($reviewId)
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'/reply'
            && $request->method() === 'DELETE'
            && $request->data()['teamId'] === $target['team_id']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
    }

    public function test_existing_owner_reply_blocks_overwrite_by_default(): void
    {
        $this->setRealReplyAllowed(true);
        $target = $this->createVerifiedTarget();
        $reviewId = 'bundle_review_existing_reply';
        $review = $this->bundleReview($reviewId, 'accounts/1/locations/2/reviews/existing', 'FIVE', 'Existing owner reply.');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::response($review),
        ]);

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--real-reply' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
            '--bundle-review-id' => $reviewId,
        ])
            ->expectsOutputToContain('already has an owner reply')
            ->assertFailed();

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/reply'));
    }

    public function test_low_star_reviews_are_blocked(): void
    {
        $this->setRealReplyAllowed(true);
        $target = $this->createVerifiedTarget();

        foreach (['ONE', 'TWO', 'THREE'] as $starRating) {
            $reviewId = 'bundle_review_'.strtolower($starRating);
            Http::preventStrayRequests();
            Http::fake([
                'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::response(
                    $this->bundleReview($reviewId, 'accounts/1/locations/2/reviews/'.$starRating, $starRating),
                ),
            ]);

            $this->artisan('greplio:bundle-test-gbp-review-reply', [
                '--real-reply' => true,
                '--team-id' => $target['team_id'],
                '--greplio-location-id' => $target['location_id'],
                '--bundle-review-id' => $reviewId,
            ])
                ->expectsOutputToContain('4-star or 5-star')
                ->assertFailed();

            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT'
                && str_contains($request->url(), '/reply'));
        }
    }

    public function test_local_risk_or_reportable_review_is_blocked(): void
    {
        $this->setRealReplyAllowed(true);
        $target = $this->createVerifiedTarget();
        $externalReviewId = 'accounts/1/locations/2/reviews/local-risk';
        $localReview = Review::factory()->create([
            'tenant_id' => Location::find($target['location_id'])->tenant_id,
            'location_id' => $target['location_id'],
            'external_review_id' => $externalReviewId,
            'rating' => 5,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $localReview->id,
            'tenant_id' => $localReview->tenant_id,
            'location_id' => $localReview->location_id,
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $localReview->id,
            'tenant_id' => $localReview->tenant_id,
            'location_id' => $localReview->location_id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ]);

        $reviewId = 'bundle_review_local_risk';
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::response(
                $this->bundleReview($reviewId, $externalReviewId, 'FIVE'),
            ),
        ]);

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--real-reply' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
            '--bundle-review-id' => $reviewId,
        ])
            ->expectsOutputToContain('risk alert')
            ->assertFailed();

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/reply'));
    }

    public function test_bundle_error_is_sanitized(): void
    {
        $this->setRealReplyAllowed(true);
        $target = $this->createVerifiedTarget();
        $reviewId = 'bundle_review_error';

        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/misc/google-business/reviews/'.$reviewId.'*' => Http::response([
                'message' => 'Google Business review reply quota exceeded for this test account.',
            ], 400),
        ]);

        $this->artisan('greplio:bundle-test-gbp-review-reply', [
            '--real-reply' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
            '--bundle-review-id' => $reviewId,
        ])
            ->expectsOutputToContain('quota exceeded')
            ->doesntExpectOutputToContain('super-secret-test-key')
            ->assertFailed();
    }

    /**
     * @return array{team_id: string, location_id: int, channel_id: string}
     */
    private function createVerifiedTarget(): array
    {
        $teamId = 'team_'.fake()->unique()->uuid();
        $channelId = 'accounts/'.fake()->numberBetween(100000, 999999).'/locations/'.fake()->numberBetween(100000, 999999);
        $location = Location::factory()->create();
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio '.$location->name,
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => 'sa_'.fake()->unique()->uuid(),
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

        return [
            'team_id' => $teamId,
            'location_id' => $location->id,
            'channel_id' => $channelId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bundleReview(
        string $id,
        string $externalReviewId,
        string $starRating,
        ?string $replyComment = null,
    ): array {
        return [
            'id' => $id,
            'socialAccountId' => 'sa_demo',
            'teamId' => 'team_demo',
            'externalReviewId' => $externalReviewId,
            'reviewerDisplayName' => 'Demo Reviewer',
            'starRating' => $starRating,
            'comment' => 'Demo review text.',
            'reviewReplyComment' => $replyComment,
        ];
    }

    private function setRealReplyAllowed(bool $allowed): void
    {
        $value = $allowed ? 'true' : 'false';
        putenv('GREPLIO_ALLOW_REAL_GBP_REVIEW_REPLY_TEST='.$value);
        $_ENV['GREPLIO_ALLOW_REAL_GBP_REVIEW_REPLY_TEST'] = $value;
        $_SERVER['GREPLIO_ALLOW_REAL_GBP_REVIEW_REPLY_TEST'] = $value;
    }
}
