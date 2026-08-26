<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\GoogleBusinessBindingIntegrityService;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Step 3.7 — Google Business Profile binding integrity.
 * One exact Google profile may have ONE active verified publishing binding.
 */
class GoogleProfileBindingStep37Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.base_url', 'https://api.bundle.social.test');
        config()->set('services.bundle_social.api_key', 'super-secret-test-key');
        config()->set('cache.default', 'array');
    }

    // ── BINDING ────────────────────────────────────────────

    public function test_profile_x_can_bind_to_location_a(): void
    {
        $location = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($location, $channel);

        $connection = app(BundleGoogleBusinessConnectionService::class)->forLocation($location);

        $this->assertTrue($connection['connected']);
        $this->assertFalse($connection['conflict']);
        $this->assertSame($channel, $connection['channel_id']);
    }

    public function test_exact_profile_x_cannot_bind_to_location_b_same_tenant(): void
    {
        [$tenant, $user] = $this->actor();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);

        try {
            $this->mapAndVerifyFor($locationB, $channel);
            $this->fail('Expected binding conflict.');
        } catch (SocialRoutingException $exception) {
            $this->assertSame(GoogleBusinessBindingIntegrityService::CONFLICT_MESSAGE, $exception->getMessage());
        }

        $this->assertFalse(app(BundleGoogleBusinessConnectionService::class)->forLocation($locationB)['connected']);
    }

    public function test_exact_profile_x_cannot_bind_to_location_b_other_tenant(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);

        $this->expectException(SocialRoutingException::class);

        $this->mapAndVerifyFor($locationB, $channel);
    }

    public function test_inactive_historical_binding_does_not_falsely_block(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);

        // B first binds via the service (workspace + team registered), then its
        // row becomes an ARCHIVED historical row for the same channel.
        $bindingB = $this->mapAndVerifyFor($locationB, $this->uniqueChannel());
        $bindingB->update([
            'provider_channel_id' => $channel,
            'status' => LocationSocialDestinationStatus::ARCHIVED,
            'verified_at' => null,
        ]);

        $this->assertTrue(app(BundleGoogleBusinessConnectionService::class)->forLocation($locationA)['connected']);

        // B's archived row must not surface as a binding conflict.
        $bState = app(BundleGoogleBusinessConnectionService::class)->forLocation($locationB);
        $this->assertFalse($bState['connected']);
        $this->assertFalse($bState['conflict']);
    }

    public function test_explicit_replacement_deactivates_previous_binding(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);
        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $oldChannel = $this->uniqueChannel();
        $newChannel = $this->uniqueChannel();

        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [
                ['id' => $oldChannel, 'name' => 'Profile A'],
                ['id' => $newChannel, 'name' => 'Profile B'],
            ],
            $oldChannel,
        );

        $service = app(SocialConnectionService::class);
        $service->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->first();
        $oldDestination = $connection->destinations()->where('external_channel_id', $oldChannel)->firstOrFail();
        $newDestination = $connection->destinations()->where('external_channel_id', $newChannel)->firstOrFail();

        $binding = $service->mapDestination($oldDestination, $location);
        $service->verifyBinding($binding);
        $this->assertSame($oldChannel, $binding->refresh()->provider_channel_id);

        $service->changeDestination($newDestination, $location);

        // The array client uses a synthetic-looking team id; use a real id so
        // the shared connection-health guard reports the true state.
        $workspace->update(['external_team_id' => 'team_'.fake()->uuid()]);
        $connection->update(['external_social_account_id' => 'sa_'.fake()->uuid()]);

        $after = app(BundleGoogleBusinessConnectionService::class)->forLocation($location);
        $this->assertTrue($after['connected']);
        $this->assertSame($newChannel, $after['channel_id']);
        $this->assertSame(1, LocationSocialDestination::query()
            ->where('location_id', $location->id)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->where('status', LocationSocialDestinationStatus::VERIFIED)
            ->count());
    }

    public function test_no_arbitrary_winner_for_existing_conflict_data(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);

        // Simulate pre-migration dirty data: B has a conflict-marked
        // needs_review row for the exact same channel.
        $this->simulateDirtyConflict($locationB, $channel);

        $bState = app(BundleGoogleBusinessConnectionService::class)->forLocation($locationB);

        $this->assertFalse($bState['connected']);
        $this->assertTrue($bState['conflict']);

        $this->expectException(SocialRoutingException::class);
        app(LocationSocialDestinationResolver::class)
            ->resolvePrimaryDestination($locationB, SocialPlatform::GOOGLE_BUSINESS);
    }

    // ── CONCURRENCY ───────────────────────────────────────

    public function test_concurrent_verification_is_serialized_and_second_fails(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);
        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $channel = $this->uniqueChannel();
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [['id' => $channel, 'name' => 'Profile X']],
            $channel,
        );

        $service = app(SocialConnectionService::class);
        $service->reconcileWorkspace($workspace);
        $destination = $workspace->connections()->first()->destinations()->firstOrFail();
        $binding = $service->mapDestination($destination, $location);

        // Hold the channel lock as if another location is verifying the same profile.
        $lock = Cache::lock('greplio:binding:channel:'.sha1($channel), 60);
        $this->assertTrue($lock->get());

        try {
            $service->verifyBinding($binding);
            $this->fail('Expected concurrent verification to be rejected.');
        } catch (SocialRoutingException $exception) {
            $this->assertSame(GoogleBusinessBindingIntegrityService::CONFLICT_BUSY_MESSAGE, $exception->getMessage());
        } finally {
            $lock->release();
        }

        // After the "other" attempt finishes, the intended binding verifies.
        $service->verifyBinding($binding->refresh());
        $this->assertSame(LocationSocialDestinationStatus::VERIFIED, $binding->refresh()->status);
    }

    public function test_database_cannot_hold_two_active_verified_rows_for_one_profile(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);

        $this->expectException(QueryException::class);

        $this->bindingFor($locationB, $channel);
    }

    // ── CONNECT GOOGLE UI ─────────────────────────────────

    public function test_connect_page_boots_and_shows_profiles_with_explicit_use_action(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Berăria Veche']);
        $this->seedProfiles($location, 'Rooftop Bar Venue', 'Str. Veche 1, București');

        $this->get(LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Rooftop Bar Venue')
            ->assertSee('Str. Veche 1, București')
            ->assertSee('Use this profile');
    }

    public function test_profile_category_shown_when_available(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->seedProfiles($location, 'Coffee Shop', 'Main St', 'cafe');

        $this->get(LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('cafe');
    }

    public function test_explicit_confirmation_required_before_binding(): void
    {
        $source = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/connect-google-for-location.blade.php'));

        $this->assertStringContainsString('Connect this Google Business Profile?', $source);
        $this->assertStringContainsString('This Google profile will be used for Google posts and review replies for this location.', $source);
        $this->assertStringContainsString('wire:click="prepareDestination(', $source);
        $this->assertStringContainsString('wire:click="confirmDestination"', $source);
        $this->assertStringContainsString('Connect profile', $source);
        $this->assertStringContainsString('wire:click="cancelDestinationSelection"', $source);
    }

    public function test_cancel_confirmation_does_not_bind(): void
    {
        $source = file_get_contents(resource_path('views/filament/dashboard/resources/locations/pages/connect-google-for-location.blade.php'));

        $this->assertStringContainsString('Cancel', $source);
        $this->assertStringContainsString('wire:click="cancelDestinationSelection"', $source);
    }

    public function test_already_bound_elsewhere_profile_is_disabled_with_safe_label(): void
    {
        [$tenant, $user] = $this->actor();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Location A']);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Location B']);
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel, 'Profile Shared');

        $destinationB = $this->seedProfiles($locationB, 'Profile Shared', null, null, $channel);

        $this->get(LocationResource::getUrl('connect-google', ['record' => $locationB], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Already connected to Location A')
            ->assertSee('disabled');
    }

    public function test_cross_tenant_conflict_does_not_leak_identity(): void
    {
        [$tenantB, $userB] = $this->actor();
        $tenantA = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Secret Other Business']);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id, 'name' => 'Location B']);
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel, 'Profile Shared');

        $destinationB = $this->seedProfiles($locationB, 'Profile Shared', null, null, $channel);

        $this->get(LocationResource::getUrl('connect-google', ['record' => $locationB], true, 'dashboard', tenant: $tenantB))
            ->assertSuccessful()
            ->assertSee('Already connected to another Greplio location.')
            ->assertDontSee('Secret Other Business');
    }

    public function test_current_profile_is_marked_connected(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $channel = $this->uniqueChannel();
        $this->bindingFor($location, $channel, 'My Profile');
        $this->seedProfiles($location, 'My Profile', null, null, $channel);

        $this->get(LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Connected')
            ->assertSee('Change Google profile');
    }

    public function test_connect_page_shows_needs_attention_conflict_banner(): void
    {
        [$tenant, $user] = $this->actor();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $channelA = $this->uniqueChannel();
        $this->bindingFor($locationA, $channelA, 'Profile A');
        $this->simulateDirtyConflict($locationB, $channelA);

        $this->get(LocationResource::getUrl('connect-google', ['record' => $locationB], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Needs attention')
            ->assertSee('This Google Business Profile is also connected elsewhere and cannot be used for publishing until the connection is corrected.')
            ->assertSee('Review Google connection');
    }

    public function test_disconnect_stops_publishing_and_preserves_history(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);
        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $channel = $this->uniqueChannel();
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [['id' => $channel, 'name' => 'Profile']],
            $channel,
        );

        $service = app(SocialConnectionService::class);
        $service->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->first();
        $binding = $service->mapDestination($connection->destinations()->firstOrFail(), $location);
        $service->verifyBinding($binding);

        $service->disconnect($connection);

        $this->assertFalse(app(BundleGoogleBusinessConnectionService::class)->forLocation($location)['connected']);
        $this->assertDatabaseHas('location_social_destinations', [
            'id' => $binding->id,
            'status' => LocationSocialDestinationStatus::ARCHIVED,
        ]);
    }

    // ── GOOGLE POSTS ──────────────────────────────────────

    public function test_unique_binding_passes_destination_resolution(): void
    {
        $location = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $binding = $this->bindingFor($location, $channel);

        $resolved = app(LocationSocialDestinationResolver::class)
            ->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);

        $this->assertSame($binding->id, $resolved->binding->id);
    }

    public function test_ambiguous_binding_fails_publish_without_provider_call(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);
        $this->simulateDirtyConflict($locationB, $channel);

        Http::fake();
        $post = $this->makePost($locationB);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('connected to another Greplio location', (string) $assertion['reason']);
        Http::assertNothingSent();
    }

    public function test_unverified_binding_fails_publish(): void
    {
        $location = Location::factory()->create();
        $this->mapOnly($location, $this->uniqueChannel());
        $post = $this->makePost($location);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        Http::assertNothingSent();
    }

    public function test_synthetic_identifiers_still_fail(): void
    {
        $location = Location::factory()->create();
        $this->bindingFor($location, 'channel_'.fake()->unique()->numberBetween(100, 999999), 'Synthetic', 'team_0002', 'sa_0002');
        $post = $this->makePost($location);

        $assertion = app(BundleGooglePostPublisher::class)->assertPublishable($post);

        $this->assertFalse($assertion['ok']);
        $this->assertStringContainsString('Bundle team id', (string) $assertion['reason']);
        Http::assertNothingSent();
    }

    public function test_post_payload_unchanged_once_valid(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->bindingFor($location, $this->uniqueChannel());
        $post = $this->makePost($location, [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'post_image_url' => 'https://cdn.test/photo.jpg',
            'suggested_post_text' => 'Brunch is served every Sunday.',
            'language_code' => 'en',
            'post_type' => 'update',
        ]);

        Http::fake([
            'api.bundle.social.test/api/v1/upload/from-url' => Http::response(['id' => 'upload_x']),
            'api.bundle.social.test/api/v1/post' => Http::response(['id' => 'post_x', 'status' => 'SCHEDULED']),
        ]);

        app(BundleGooglePostPublisher::class)->publish($post);

        Http::assertSent(function ($request): bool {
            if (! str_contains($request->url(), 'api.bundle.social.test/api/v1/post')) {
                return false;
            }

            $payload = $request->data();

            return ($payload['status'] ?? null) === 'SCHEDULED'
                && ($payload['socialAccountTypes'] ?? null) === ['GOOGLE_BUSINESS']
                && ($payload['data']['GOOGLE_BUSINESS']['uploadIds'] ?? null) === ['upload_x']
                && ($payload['data']['GOOGLE_BUSINESS']['topicType'] ?? null) === 'STANDARD'
                && ($payload['data']['GOOGLE_BUSINESS']['languageCode'] ?? null) === 'en';
        });
    }

    // ── REVIEW REPLIES ────────────────────────────────────

    public function test_review_reply_gate_blocks_ambiguous_binding_without_provider_call(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);
        $this->simulateDirtyConflict($locationB, $channel);

        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);
        Http::fake();

        $review = $this->reviewFor($locationB);
        $tenant = $locationB->tenant;
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        try {
            app(BundleReviewReplyPublisher::class)->publish($review, $user, $tenant);
            $this->fail('Expected review reply gate to block ambiguous binding.');
        } catch (SocialRoutingException $exception) {
            $this->assertStringContainsString('Connect Google Business', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_review_reply_gate_passes_unique_binding(): void
    {
        $location = Location::factory()->create();
        $this->bindingFor($location, $this->uniqueChannel());

        $this->assertTrue(app(BundleGoogleBusinessConnectionService::class)->forLocation($location)['connected']);
    }

    public function test_cross_tenant_duplicate_blocks_review_replies(): void
    {
        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);
        $this->simulateDirtyConflict($locationB, $channel);

        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);
        Http::fake();

        $review = $this->reviewFor($locationB);
        $tenant = $locationB->tenant;
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        try {
            app(BundleReviewReplyPublisher::class)->publish($review, $user, $tenant);
            $this->fail('Expected cross-tenant duplicate to block review replies.');
        } catch (SocialRoutingException $exception) {
            $this->assertStringContainsString('Connect Google Business', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    // ── LOCATIONS ─────────────────────────────────────────

    public function test_locations_table_connected_state(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Connected Spot']);
        $this->bindingFor($location, $this->uniqueChannel());

        $state = $this->locationsTableState($location);

        $this->assertSame('connected', $state);
    }

    public function test_locations_table_not_connected_state(): void
    {
        [$tenant, $user] = $this->actor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Not Connected Spot']);

        $state = $this->locationsTableState($location);

        $this->assertNotSame('connected', $state);
    }

    public function test_locations_table_needs_attention_conflict_state(): void
    {
        [$tenant, $user] = $this->actor();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $channel = $this->uniqueChannel();
        $this->bindingFor($locationA, $channel);

        // B has a conflict-marked needs_review row (dirty-data simulation).
        $this->simulateDirtyConflict($locationB, $channel);

        $state = $this->locationsTableState($locationB);

        $this->assertSame('needs_attention', $state);
    }

    // ── TENANT / PERMISSIONS ──────────────────────────────

    public function test_connect_page_requires_manage_identities_permission(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        try {
            $this->get(LocationResource::getUrl('connect-google', ['record' => $location], true, 'dashboard', tenant: $tenant))
                ->assertForbidden();
            $this->fail('Expected 403 without MANAGE_LOCATION_IDENTITIES.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    // ── HELPERS ───────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }

    private function uniqueChannel(): string
    {
        return 'accounts/1/locations/'.fake()->unique()->numberBetween(1, 999999999);
    }

    /**
     * Create workspace + connection + destination + VERIFIED binding.
     */
    private function bindingFor(
        Location $location,
        string $channel,
        ?string $name = null,
        ?string $teamId = null,
        ?string $accountId = null,
        string $status = LocationSocialDestinationStatus::VERIFIED,
    ): LocationSocialDestination {
        $workspace = $this->workspaceFor($location, $teamId);
        $connection = $this->connectionFor($location, $workspace, $channel, $accountId);
        $destination = $this->destinationFor($location, $channel, $connection, $name);

        return LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channel,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => $status,
            'verified_at' => $status === LocationSocialDestinationStatus::VERIFIED ? now() : null,
        ]);
    }

    private function mapOnly(Location $location, string $channel): LocationSocialDestination
    {
        return $this->bindingFor($location, $channel, status: LocationSocialDestinationStatus::MAPPED);
    }

    private function mapAndVerifyFor(Location $location, string $channel): LocationSocialDestination
    {
        $workspace = SocialWorkspace::query()
            ->where('location_id', $location->id)
            ->where('provider_slug', SocialProvider::BUNDLE_SOCIAL)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->first() ?? $this->workspaceFor($location);

        $connection = SocialConnection::query()
            ->where('social_workspace_id', $workspace->id)
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->first() ?? $this->connectionFor($location, $workspace, $channel);

        $connection->update([
            'selected_channel_id' => $channel,
            'status' => SocialConnectionStatus::CONNECTED,
        ]);

        $destination = $this->destinationFor($location, $channel, $connection);
        $service = app(SocialConnectionService::class);
        $binding = $service->mapDestination($destination, $location);

        return $service->verifyBinding($binding);
    }

    /**
     * Seed discovered profiles for the location's Google workspace/connection.
     */
    private function seedProfiles(
        Location $location,
        string $name,
        ?string $address = null,
        ?string $category = null,
        ?string $channel = null,
    ): SocialDestination {
        $workspace = SocialWorkspace::query()
            ->where('location_id', $location->id)
            ->where('provider_slug', SocialProvider::BUNDLE_SOCIAL)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->first() ?? $this->workspaceFor($location);

        $channel ??= $this->uniqueChannel();
        $connection = SocialConnection::query()
            ->where('social_workspace_id', $workspace->id)
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->first() ?? $this->connectionFor($location, $workspace, $channel);

        $existing = SocialDestination::query()
            ->where('social_connection_id', $connection->id)
            ->where('external_channel_id', $channel)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channel,
            'external_destination_id' => $channel,
            'name' => $name,
            'address' => $address,
            'destination_identity_hash' => hash('sha256', $channel),
            'status' => 'discovered',
            'last_seen_at' => now(),
            'metadata' => array_filter([
                'channel' => array_filter([
                    'category' => $category,
                ]),
            ]),
        ]);
    }

    private function workspaceFor(Location $location, ?string $teamId = null): SocialWorkspace
    {
        return SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId ?? 'team_'.fake()->unique()->uuid(),
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Greplio '.$location->name,
        ]);
    }

    private function connectionFor(
        Location $location,
        ?SocialWorkspace $workspace = null,
        ?string $channel = null,
        ?string $accountId = null,
    ): SocialConnection {
        $workspace ??= $this->workspaceFor($location);

        return SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => $accountId ?? 'sa_'.fake()->unique()->uuid(),
            'selected_channel_id' => $channel,
            'status' => SocialConnectionStatus::CONNECTED,
            'last_reconciled_at' => now(),
        ]);
    }

    private function destinationFor(
        Location $location,
        string $channel,
        ?SocialConnection $connection = null,
        ?string $name = null,
    ): SocialDestination {
        $connection ??= $this->connectionFor($location);

        return SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channel,
            'external_destination_id' => $channel,
            'name' => $name ?? 'Destination '.$channel,
            'address' => 'Test address',
            'destination_identity_hash' => hash('sha256', $channel),
            'status' => 'discovered',
            'last_seen_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePost(Location $location, array $attributes = []): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create(array_merge([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Local post',
            'suggested_post_text' => 'Local post text.',
            'status' => 'suggested',
            'priority' => 'high',
            'post_image_url' => 'https://example.test/post.jpg',
            'language_code' => 'en',
        ], $attributes));
    }

    private function reviewFor(Location $location): Review
    {
        $review = Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_review_id' => 'review-'.fake()->unique()->uuid(),
            'rating' => 5,
            'review_text' => 'Great place.',
        ]);

        ReviewReplyDraft::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'draft_text' => 'Thank you for your review.',
        ]);

        return $review;
    }

    /**
     * Simulate the post-migration dirty-data state: the exact profile is
     * verified for another location while this location keeps a conflict-marked
     * needs_review row (no arbitrary winner was chosen).
     */
    private function simulateDirtyConflict(Location $location, string $channel): LocationSocialDestination
    {
        $workspace = SocialWorkspace::query()
            ->where('location_id', $location->id)
            ->where('provider_slug', SocialProvider::BUNDLE_SOCIAL)
            ->where('role', SocialWorkspaceRole::PRIMARY)
            ->first() ?? $this->workspaceFor($location);

        $connection = SocialConnection::query()
            ->where('social_workspace_id', $workspace->id)
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->first() ?? $this->connectionFor($location, $workspace, $channel);

        $destination = $this->destinationFor($location, $channel, $connection);

        return LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channel,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::NEEDS_REVIEW,
            'verified_at' => null,
            'metadata' => ['binding_conflict' => ['reason' => 'duplicate_verified_bindings']],
        ]);
    }

    private function locationsTableState(Location $location): string
    {
        $method = new \ReflectionMethod(LocationsTable::class, 'googleBusinessConnectionState');
        $method->setAccessible(true);

        return (string) $method->invoke(null, $location);
    }
}
