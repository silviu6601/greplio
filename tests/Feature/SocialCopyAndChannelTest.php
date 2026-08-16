<?php

namespace Tests\Feature;

use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;

class SocialCopyAndChannelTest extends FeatureTest
{
    public function test_google_business_copy_with_wrong_inherited_channel_fails_verification(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $sourceLocation = Location::factory()->create();
        $targetLocation = Location::factory()->create();
        $sourceWorkspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($sourceLocation);
        $targetWorkspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($targetLocation);
        $service = app(SocialConnectionService::class);

        $client->addConnectedAccount(
            $sourceWorkspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [
                ['id' => 'channel_source', 'name' => 'Source destination'],
                ['id' => 'channel_target', 'name' => 'Target destination'],
            ],
            'channel_source',
        );
        $service->reconcileWorkspace($sourceWorkspace);
        $sourceConnection = $sourceWorkspace->connections()->first();

        $service->copyConnection($sourceConnection, $targetWorkspace, false);
        $targetConnection = $targetWorkspace->connections()->first();

        $this->assertSame('channel_source', $targetConnection->selected_channel_id);

        $targetDestination = $targetConnection->destinations()
            ->where('external_channel_id', 'channel_target')
            ->firstOrFail();
        $binding = $service->mapDestination($targetDestination, $targetLocation);

        $this->expectException(SocialRoutingException::class);
        $service->verifyBinding($binding);
    }

    public function test_google_business_set_channel_success_verifies_exact_target(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $service = app(SocialConnectionService::class);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [
                ['id' => 'channel_a', 'name' => 'Location A'],
                ['id' => 'channel_b', 'name' => 'Location B'],
            ],
            'channel_a',
        );
        $service->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->first();
        $connection = $service->setChannel($connection, 'channel_b');
        $destination = $connection->destinations()->where('external_channel_id', 'channel_b')->firstOrFail();
        $binding = $service->mapDestination($destination, $location);
        $binding = $service->verifyBinding($binding);

        $this->assertSame('verified', $binding->status);
        $this->assertSame('channel_b', $connection->selected_channel_id);
    }

    public function test_facebook_channel_mapping_uses_set_channel(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $service = app(SocialConnectionService::class);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::FACEBOOK,
            'facebook-user-1',
            'page-external-1',
            [['id' => 'page_1', 'name' => 'Facebook Page 1']],
            'page_1',
        );
        $service->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->where('provider', SocialPlatform::FACEBOOK)->firstOrFail();
        $destination = $connection->destinations()->firstOrFail();
        $binding = $service->mapDestination($destination, $location);
        $binding = $service->verifyBinding($binding);

        $this->assertSame('verified', $binding->status);
        $this->assertSame(SocialConnectionStatus::CONNECTED, $connection->fresh()->status);
    }

    public function test_same_external_destination_through_two_identities_is_not_auto_promoted(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspaceA = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $workspaceB = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace(
            Location::factory()->create(['tenant_id' => $location->tenant_id])
        );
        $service = app(SocialConnectionService::class);
        $channel = ['id' => 'channel_same', 'name' => 'Shared destination'];

        foreach ([[$workspaceA, 'user-a'], [$workspaceB, 'user-b']] as [$workspace, $userId]) {
            $client->addConnectedAccount(
                $workspace->external_team_id,
                SocialPlatform::GOOGLE_BUSINESS,
                $userId,
                'accounts/'.$userId,
                [$channel],
                'channel_same',
            );
            $service->reconcileWorkspace($workspace);
        }

        $destinationA = $workspaceA->connections()->first()->destinations()->firstOrFail();
        $service->mapDestination($destinationA, $location);
        $destinationB = $workspaceB->connections()->first()->destinations()->firstOrFail();

        $this->expectException(SocialRoutingException::class);
        $service->mapDestination($destinationB, $location);
    }
}
