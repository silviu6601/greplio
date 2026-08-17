<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\BundleSocialPortalService;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use App\Services\Greplio\LocationProviderActionService;

class BundleSocialProvisioningTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_portal_service_uses_canonical_workspace_and_google_business(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);

        $url = app(BundleSocialPortalService::class)->createForWorkspace(
            $workspace,
            'https://dev.greplio.com/dashboard/test/social-destinations?bundle_social_return=1',
        );

        $this->assertStringContainsString('bundle.social.test/connect', $url);
        $this->assertStringContainsString('team='.$workspace->external_team_id, $url);
        $this->assertStringNotContainsString('api_key', $url);
    }

    public function test_change_destination_verifies_new_exact_binding(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user',
            'accounts/test',
            [
                ['id' => 'channel_a', 'name' => 'Business A'],
                ['id' => 'channel_b', 'name' => 'Business B'],
            ],
            'channel_a',
        );

        $service = app(SocialConnectionService::class);
        $service->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->first();
        $destinationA = $connection->destinations()->where('external_channel_id', 'channel_a')->firstOrFail();
        $destinationB = $connection->destinations()->where('external_channel_id', 'channel_b')->firstOrFail();

        $service->mapDestination($destinationA, $location);
        $binding = $service->changeDestination($destinationB, $location);

        $this->assertSame(LocationSocialDestinationStatus::VERIFIED, $binding->status);
        $this->assertSame('channel_b', $binding->provider_channel_id);
        $this->assertSame('channel_b', $connection->fresh()->selected_channel_id);
        $this->assertDatabaseHas('location_social_destinations', [
            'location_id' => $location->id,
            'provider_channel_id' => 'channel_b',
            'status' => LocationSocialDestinationStatus::VERIFIED,
        ]);
        $this->assertSame(1, $location->locationSocialDestinations()->count());
    }

    public function test_ambiguous_shared_workspace_disconnect_fails_closed(): void
    {
        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);

        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $teamId = 'team_shared';

        $workspaceA = SocialWorkspace::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Shared workspace A',
        ]);
        SocialWorkspace::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationB->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => $teamId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
            'name' => 'Shared workspace B',
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'social_workspace_id' => $workspaceA->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => 'sa_shared',
            'selected_channel_id' => 'channel_a',
            'status' => SocialConnectionStatus::CONNECTED,
        ]);
        SocialDestination::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => 'channel_a',
            'external_destination_id' => 'accounts/test/locations/a',
            'name' => 'Business A',
            'destination_identity_hash' => hash('sha256', 'channel_a'),
            'status' => 'discovered',
        ]);

        $this->expectException(SocialRoutingException::class);
        app(SocialConnectionService::class)->disconnect($connection);
    }

    public function test_provider_action_service_keeps_customer_states_simple(): void
    {
        $location = Location::factory()->create();

        $actions = app(LocationProviderActionService::class)->forLocation($location);

        $this->assertSame('connect_google', $actions['primary_action']['key']);
        $this->assertFalse($actions['health']['review_reply_ready']);
    }
}
