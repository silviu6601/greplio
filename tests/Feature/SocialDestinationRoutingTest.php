<?php

namespace Tests\Feature;

use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;

class SocialDestinationRoutingTest extends FeatureTest
{
    public function test_resolver_fails_closed_without_verified_binding(): void
    {
        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);

        $this->expectException(SocialRoutingException::class);

        app(LocationSocialDestinationResolver::class)->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);
    }

    public function test_resolver_accepts_verified_matching_channel(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [['id' => 'channel_1', 'name' => 'Correct Location']],
            'channel_1',
        );

        $connectionService = app(SocialConnectionService::class);
        $connectionService->reconcileWorkspace($workspace);
        $destination = $workspace->connections()->first()->destinations()->firstOrFail();
        $binding = $connectionService->mapDestination($destination, $location);
        $binding = $connectionService->verifyBinding($binding);

        $resolved = app(LocationSocialDestinationResolver::class)
            ->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);

        $this->assertSame($binding->id, $resolved->binding->id);
        $this->assertSame('channel_1', $resolved->channelId());
    }

    public function test_wrong_selected_channel_blocks_routing(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [['id' => 'channel_1', 'name' => 'Mapped Location']],
            'channel_2',
        );

        $connectionService = app(SocialConnectionService::class);
        $connectionService->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->first();
        $connection->update(['selected_channel_id' => 'channel_2']);
        $destination = $connection->destinations()->firstOrFail();

        $binding = $connectionService->mapDestination($destination, $location);

        $this->expectException(SocialRoutingException::class);
        $connectionService->verifyBinding($binding);
    }

    public function test_wrong_tenant_location_blocks_mapping(): void
    {
        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($locationA);
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $workspace->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $connection->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
        ]);

        $this->expectException(SocialRoutingException::class);

        app(SocialConnectionService::class)->mapDestination($destination, $locationB);
    }

    public function test_duplicate_primary_destination_is_blocked(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [
                ['id' => 'channel_1', 'name' => 'First destination'],
                ['id' => 'channel_2', 'name' => 'Second destination'],
            ],
            'channel_1',
        );

        $service = app(SocialConnectionService::class);
        $service->reconcileWorkspace($workspace);
        $destinations = $workspace->connections()->first()->destinations()->orderBy('id')->get();
        $service->mapDestination($destinations[0], $location);

        $this->expectException(SocialRoutingException::class);

        $service->mapDestination($destinations[1], $location);
    }

    public function test_disconnecting_one_location_does_not_affect_another_location(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $workspaceA = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($locationA);
        $workspaceB = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($locationB);
        $connectionService = app(SocialConnectionService::class);

        foreach ([$workspaceA, $workspaceB] as $workspace) {
            $client->addConnectedAccount(
                $workspace->external_team_id,
                SocialPlatform::GOOGLE_BUSINESS,
                'google-user-1',
                'accounts/1',
                [['id' => 'channel_'.$workspace->id, 'name' => $workspace->location->name]],
                'channel_'.$workspace->id,
            );
            $connectionService->reconcileWorkspace($workspace);
        }

        $connectionA = $workspaceA->connections()->first();
        $connectionService->disconnect($connectionA);

        $this->assertDatabaseHas('social_connections', [
            'id' => $workspaceB->connections()->first()->id,
            'status' => SocialConnectionStatus::CONNECTED,
        ]);
        $this->assertDatabaseHas('social_connections', [
            'id' => $connectionA->id,
            'status' => SocialConnectionStatus::DISCONNECTED,
        ]);
    }
}
