<?php

namespace Tests\Feature\Console\Commands;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\FeatureTest;

class GreplioBundleTestGbpPostCommandTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['env'] = 'testing';
        putenv('APP_ENV=testing');
        $_ENV['APP_ENV'] = 'testing';
        $this->setRealPostAllowed(false);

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
        $this->setRealPostAllowed(false);

        parent::tearDown();
    }

    public function test_command_refuses_production(): void
    {
        $this->app['env'] = 'production';
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-post')
            ->expectsOutputToContain('refuses to run in production')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_real_schedule_refuses_without_env_flag(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--real-schedule' => true,
            '--team-id' => 'team_without_flag',
        ])
            ->expectsOutputToContain('GREPLIO_ALLOW_REAL_GBP_POST_TEST')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_command_does_not_print_api_key(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--dry-run' => true,
            '--team-id' => 'team_secret_test',
        ])
            ->doesntExpectOutputToContain('super-secret-test-key')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_dry_run_makes_no_http_call(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--dry-run' => true,
            '--team-id' => 'team_dry_run',
        ])
            ->expectsOutputToContain('dry_run')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_missing_api_key_fails_safely(): void
    {
        config()->set('services.bundle_social.api_key', '');
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--connectivity-check' => true,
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

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--draft-only' => true,
        ])
            ->expectsOutputToContain('--team-id')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_missing_google_business_connection_fails_safely(): void
    {
        $teamId = 'team_no_gbp';
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/team/*' => Http::response([
                'id' => $teamId,
                'name' => 'No GBP Team',
            ]),
            'https://api.bundle.social.test/api/v1/social-account/by-type*' => Http::response([
                'message' => 'Social account not found',
            ], 404),
        ]);

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--connectivity-check' => true,
            '--team-id' => $teamId,
        ])
            ->expectsOutputToContain('not found')
            ->assertFailed();

        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://api.bundle.social.test/api/v1/post');
    }

    public function test_connectivity_check_reports_connected_google_business_account(): void
    {
        $teamId = 'team_connected';
        $accountId = 'sa_connected';
        $channelId = 'accounts/123456/locations/987654';
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/team/*' => Http::response([
                'id' => $teamId,
                'name' => 'Connected Team',
            ]),
            'https://api.bundle.social.test/api/v1/social-account/by-type*' => Http::response([
                'id' => $accountId,
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => $teamId,
                'displayName' => 'Connected GBP',
                'channels' => [
                    ['id' => $channelId, 'name' => 'Connected Location'],
                ],
            ]),
        ]);

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--connectivity-check' => true,
            '--team-id' => $teamId,
        ])
            ->expectsOutputToContain('connected')
            ->assertSuccessful();
    }

    public function test_draft_only_sends_draft_status(): void
    {
        $target = $this->createVerifiedTarget();
        $postId = 'post_draft_1';
        Http::preventStrayRequests();
        Http::fake($this->bundleFakes($target['team_id'], $target['channel_id'], $postId, 'DRAFT'));
        Mail::fake();

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--draft-only' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
        ])
            ->expectsOutputToContain($postId)
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.bundle.social.test/api/v1/post'
            && $request->data()['status'] === 'DRAFT'
            && $request->data()['teamId'] === $target['team_id']
            && $request->data()['socialAccountTypes'] === ['GOOGLE_BUSINESS']
            && $request->data()['data']['GOOGLE_BUSINESS']['text'] === 'This is a short DEV test post from Greplio to verify Google Business Profile scheduling through Bundle.social. Please ignore.'
            && $request->data()['title'] === 'Greplio DEV GBP posting test');

        Mail::assertNothingSent();
    }

    public function test_real_schedule_sends_scheduled_only_when_env_flag_is_true(): void
    {
        $this->setRealPostAllowed(true);
        $target = $this->createVerifiedTarget();
        $postId = 'post_scheduled_1';
        $postDate = now()->addHour()->utc()->toIso8601String();
        Http::preventStrayRequests();
        Http::fake($this->bundleFakes($target['team_id'], $target['channel_id'], $postId, 'SCHEDULED'));

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--real-schedule' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
            '--post-date' => $postDate,
        ])
            ->expectsOutputToContain($postId)
            ->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.bundle.social.test/api/v1/post'
            && $request->data()['status'] === 'SCHEDULED'
            && $request->data()['postDate'] === $postDate
            && $request->data()['socialAccountTypes'] === ['GOOGLE_BUSINESS']);
    }

    public function test_payload_includes_team_id_google_business_and_safe_copy(): void
    {
        $target = $this->createVerifiedTarget();
        $postId = 'post_payload_1';
        Http::preventStrayRequests();
        Http::fake($this->bundleFakes($target['team_id'], $target['channel_id'], $postId, 'DRAFT'));

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--draft-only' => true,
            '--team-id' => $target['team_id'],
            '--location-id' => $target['location_id'],
        ])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.bundle.social.test/api/v1/post'
            && $request->data()['teamId'] === $target['team_id']
            && $request->data()['socialAccountTypes'] === ['GOOGLE_BUSINESS']
            && $request->data()['title'] === 'Greplio DEV GBP posting test'
            && str_contains($request->data()['data']['GOOGLE_BUSINESS']['text'], 'DEV test')
            && $request->data()['data']['GOOGLE_BUSINESS']['topicType'] === 'STANDARD');
    }

    public function test_bundle_error_response_is_handled_and_reported(): void
    {
        $target = $this->createVerifiedTarget();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.bundle.social.test/api/v1/team/*' => Http::response([
                'id' => $target['team_id'],
                'name' => 'Error Team',
            ]),
            'https://api.bundle.social.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'sa_error',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => $target['team_id'],
                'channels' => [
                    ['id' => $target['channel_id'], 'name' => 'Error Location'],
                ],
            ]),
            'https://api.bundle.social.test/api/v1/post' => Http::response([
                'message' => 'Google Business quota exceeded for this test account',
            ], 400),
        ]);

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--draft-only' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
        ])
            ->expectsOutputToContain('quota exceeded')
            ->assertFailed();
    }

    public function test_no_google_direct_api_endpoint_is_called(): void
    {
        $target = $this->createVerifiedTarget();
        $postId = 'post_no_google_direct';
        Http::preventStrayRequests();
        Http::fake($this->bundleFakes($target['team_id'], $target['channel_id'], $postId, 'DRAFT'));

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--draft-only' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
        ])->assertSuccessful();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleapis.com')
            || str_contains($request->url(), 'mybusiness'));
    }

    public function test_no_real_emails_are_sent(): void
    {
        $target = $this->createVerifiedTarget();
        $postId = 'post_no_email';
        Http::preventStrayRequests();
        Http::fake($this->bundleFakes($target['team_id'], $target['channel_id'], $postId, 'DRAFT'));
        Mail::fake();

        $this->artisan('greplio:bundle-test-gbp-post', [
            '--draft-only' => true,
            '--team-id' => $target['team_id'],
            '--greplio-location-id' => $target['location_id'],
        ])->assertSuccessful();

        Mail::assertNothingSent();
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
    private function bundleFakes(string $teamId, string $channelId, string $postId, string $status): array
    {
        return [
            'https://api.bundle.social.test/api/v1/team/*' => Http::response([
                'id' => $teamId,
                'name' => 'Test Team',
            ]),
            'https://api.bundle.social.test/api/v1/social-account/by-type*' => Http::response([
                'id' => 'sa_'.fake()->unique()->uuid(),
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => $teamId,
                'displayName' => 'Test GBP',
                'channels' => [
                    ['id' => $channelId, 'name' => 'Test Location'],
                ],
            ]),
            'https://api.bundle.social.test/api/v1/post' => Http::response([
                'id' => $postId,
                'status' => $status,
                'teamId' => $teamId,
            ]),
            'https://api.bundle.social.test/api/v1/post/*' => Http::response([
                'id' => $postId,
                'status' => $status,
                'teamId' => $teamId,
            ]),
        ];
    }

    private function setRealPostAllowed(bool $allowed): void
    {
        $value = $allowed ? 'true' : 'false';
        putenv('GREPLIO_ALLOW_REAL_GBP_POST_TEST='.$value);
        $_ENV['GREPLIO_ALLOW_REAL_GBP_POST_TEST'] = $value;
        $_SERVER['GREPLIO_ALLOW_REAL_GBP_POST_TEST'] = $value;
    }
}
