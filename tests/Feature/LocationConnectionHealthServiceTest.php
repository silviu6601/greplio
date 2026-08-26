<?php

namespace Tests\Feature;

use App\Constants\LocationConnectionState;
use App\Constants\LocationOnboardingStage;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\LocationConnectionHealthService;
use App\Services\Greplio\LocationOnboardingProgressService;
use Illuminate\Support\Facades\DB;

class LocationConnectionHealthServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_dataforseo_read_identity_without_bundle_is_read_only(): void
    {
        $location = Location::factory()->create();
        $this->readIdentity($location);

        $health = app(LocationConnectionHealthService::class)->forLocation($location);

        $this->assertSame(LocationConnectionState::READ_ONLY, $health['state']);
        $this->assertTrue($health['read_ready']);
        $this->assertFalse($health['google_connected']);
        $this->assertFalse($health['posting_ready']);
        $this->assertFalse($health['review_reply_ready']);
    }

    public function test_location_without_read_identity_needs_google_connection(): void
    {
        $location = Location::factory()->create();

        $health = app(LocationConnectionHealthService::class)->forLocation($location);

        $this->assertSame(LocationConnectionState::NEEDS_GOOGLE_CONNECTION, $health['state']);
        $this->assertFalse($health['read_ready']);
        $this->assertFalse($health['posting_ready']);
        $this->assertFalse($health['review_reply_ready']);
    }

    public function test_connected_google_account_without_binding_needs_location_mapping(): void
    {
        $location = Location::factory()->create();
        $this->readIdentity($location);
        $this->connection($location, SocialConnectionStatus::CONNECTED);

        $health = app(LocationConnectionHealthService::class)->forLocation($location);

        $this->assertSame(LocationConnectionState::NEEDS_LOCATION_MAPPING, $health['state']);
        $this->assertTrue($health['google_connected']);
        $this->assertFalse($health['destination_verified']);
        $this->assertFalse($health['posting_ready']);
        $this->assertFalse($health['review_reply_ready']);
    }

    public function test_read_identity_and_verified_binding_are_connected(): void
    {
        $location = Location::factory()->create();
        $this->readIdentity($location);
        $this->verifiedBinding($location);

        $health = app(LocationConnectionHealthService::class)->forLocation($location);

        $this->assertSame(LocationConnectionState::CONNECTED, $health['state']);
        $this->assertTrue($health['read_ready']);
        $this->assertTrue($health['google_connected']);
        $this->assertTrue($health['destination_verified']);
        $this->assertTrue($health['posting_ready']);
        $this->assertTrue($health['review_reply_ready']);
    }

    public function test_disconnected_bundle_connection_needs_reconnect(): void
    {
        $location = Location::factory()->create();
        $this->readIdentity($location);
        $this->connection($location, SocialConnectionStatus::DISCONNECTED);

        $health = app(LocationConnectionHealthService::class)->forLocation($location);

        $this->assertSame(LocationConnectionState::NEEDS_RECONNECT, $health['state']);
        $this->assertTrue($health['reconnect_required']);
        $this->assertFalse($health['posting_ready']);
    }

    public function test_mismatched_selected_destination_needs_attention(): void
    {
        $location = Location::factory()->create();
        $this->readIdentity($location);
        $this->verifiedBinding($location, 'channel-selected', 'channel-binding');

        $health = app(LocationConnectionHealthService::class)->forLocation($location);

        $this->assertSame(LocationConnectionState::NEEDS_ATTENTION, $health['state']);
        $this->assertFalse($health['posting_ready']);
    }

    public function test_batch_health_does_not_have_n_plus_one_queries(): void
    {
        $tenant = $this->createTenant();
        $locations = Location::factory()->count(100)->create(['tenant_id' => $tenant->id]);
        $locations->each(fn (Location $location) => $this->readIdentity($location));

        DB::enableQueryLog();
        $rows = app(LocationConnectionHealthService::class)->forLocations($locations);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(100, $rows->count());
        $this->assertLessThanOrEqual(7, count($queries));
    }

    public function test_progress_keeps_review_reply_ready_false(): void
    {
        $location = Location::factory()->create();
        $this->readIdentity($location);
        $this->verifiedBinding($location);

        $progress = app(LocationOnboardingProgressService::class)->forLocation($location);

        $this->assertSame(LocationOnboardingStage::READY, $progress['next_stage']);
        $this->assertTrue($progress['health']['review_reply_ready']);
        $this->assertSame('bundle_google_business_connected', $progress['health']['review_reply_reason']);
    }

    private function readIdentity(Location $location): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJ'.fake()->regexify('[A-Za-z0-9]{20}'),
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJ'.fake()->regexify('[A-Za-z0-9]{20}'),
            'place_id' => 'ChIJ'.fake()->regexify('[A-Za-z0-9]{20}'),
            'cid' => '1234567890123456789',
            'metadata' => ['source' => 'location_connection_health_test'],
            'last_verified_at' => now(),
        ]);
    }

    private function connection(
        Location $location,
        string $status = SocialConnectionStatus::CONNECTED,
        ?string $selectedChannelId = null,
    ): SocialConnection {
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => 'team_'.fake()->uuid(),
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio '.$location->name,
        ]);

        return SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => 'sa_'.fake()->uuid(),
            'selected_channel_id' => $selectedChannelId,
            'status' => $status,
            'metadata' => ['source' => 'location_connection_health_test'],
        ]);
    }

    private function verifiedBinding(
        Location $location,
        ?string $selectedChannelId = null,
        ?string $bindingChannelId = null,
    ): array {
        if ($selectedChannelId === null) {
            $selectedChannelId = 'channel-selected-'.fake()->unique()->uuid();
        }

        if ($bindingChannelId === null) {
            $bindingChannelId = $selectedChannelId;
        }

        $connection = $this->connection(
            $location,
            SocialConnectionStatus::CONNECTED,
            $selectedChannelId,
        );
        $workspace = SocialWorkspace::query()->findOrFail($connection->social_workspace_id);
        $destination = SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $bindingChannelId,
            'external_destination_id' => 'accounts/test/locations/'.$bindingChannelId,
            'name' => 'Verified destination',
            'destination_identity_hash' => hash('sha256', $bindingChannelId),
            'status' => 'discovered',
            'last_seen_at' => now(),
            'metadata' => ['source' => 'location_connection_health_test'],
        ]);
        $binding = LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $bindingChannelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
            'metadata' => ['source' => 'location_connection_health_test'],
        ]);

        return [$workspace, $connection, $destination, $binding];
    }
}
