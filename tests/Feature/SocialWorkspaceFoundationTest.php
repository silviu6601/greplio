<?php

namespace Tests\Feature;

use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Models\SocialConnection;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use Illuminate\Database\QueryException;

class SocialWorkspaceFoundationTest extends FeatureTest
{
    public function test_primary_workspace_provisioning_is_idempotent(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $service = app(SocialWorkspaceService::class);

        $first = $service->ensurePrimaryWorkspace($location);
        $second = $service->ensurePrimaryWorkspace($location);

        $this->assertSame($first->id, $second->id);
        $this->assertNotNull($first->external_team_id);
        $this->assertSame($first->external_team_id, $second->external_team_id);
        $this->assertSame(1, SocialWorkspace::query()->where('location_id', $location->id)->count());
    }

    public function test_primary_workspace_duplicate_record_is_blocked_by_unique_index(): void
    {
        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);

        $this->expectException(QueryException::class);

        SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => $workspace->provider_slug,
            'external_team_id' => 'team_duplicate',
            'role' => $workspace->role,
            'status' => 'active',
        ]);
    }

    public function test_one_provider_account_can_be_shared_across_five_locations(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $tenant = $this->createTenant();
        $locations = Location::factory()->count(5)->create(['tenant_id' => $tenant->id]);
        $workspaces = [];

        foreach ($locations as $location) {
            $workspaces[] = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        }

        $source = $workspaces[0];
        $channel = [
            'id' => 'channel_1',
            'name' => 'Shared Google Location',
            'externalId' => 'accounts/1/locations/1',
        ];
        $client->addConnectedAccount(
            $source->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [$channel],
            'channel_1',
        );

        app(SocialConnectionService::class)->reconcileWorkspace($source);
        $sourceConnection = $source->connections()->where('provider', SocialPlatform::GOOGLE_BUSINESS)->firstOrFail();

        foreach ($workspaces as $index => $workspace) {
            if ($index === 0) {
                continue;
            }

            app(SocialConnectionService::class)->copyConnection($sourceConnection, $workspace);

            $this->assertDatabaseHas('social_connections', [
                'social_workspace_id' => $workspace->id,
                'provider' => SocialPlatform::GOOGLE_BUSINESS,
            ]);
        }

        $this->assertSame(5, SocialConnection::query()
            ->whereIn('social_workspace_id', collect($workspaces)->pluck('id'))
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->count());
    }

    public function test_two_provider_identities_can_support_disjoint_locations(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $tenant = $this->createTenant();
        $locations = Location::factory()->count(5)->create(['tenant_id' => $tenant->id]);
        $workspaceService = app(SocialWorkspaceService::class);
        $connectionService = app(SocialConnectionService::class);

        $firstGroup = $locations->take(3);
        $secondGroup = $locations->slice(3);

        foreach ($firstGroup as $location) {
            $workspace = $workspaceService->ensurePrimaryWorkspace($location);
            $client->addConnectedAccount(
                $workspace->external_team_id,
                SocialPlatform::GOOGLE_BUSINESS,
                'google-user-a',
                'accounts/a',
                [['id' => 'channel-a-'.$location->id, 'name' => 'A '.$location->name]],
                'channel-a-'.$location->id,
            );
            $connectionService->reconcileWorkspace($workspace);
        }

        foreach ($secondGroup as $location) {
            $workspace = $workspaceService->ensurePrimaryWorkspace($location);
            $client->addConnectedAccount(
                $workspace->external_team_id,
                SocialPlatform::GOOGLE_BUSINESS,
                'google-user-b',
                'accounts/b',
                [['id' => 'channel-b-'.$location->id, 'name' => 'B '.$location->name]],
                'channel-b-'.$location->id,
            );
            $connectionService->reconcileWorkspace($workspace);
        }

        $this->assertSame(3, SocialConnection::query()
            ->whereIn('social_workspace_id', $firstGroup->map(fn ($location) => $location->socialWorkspaces()->first()->id))
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->count());
        $this->assertSame(2, SocialConnection::query()
            ->whereIn('social_workspace_id', $secondGroup->map(fn ($location) => $location->socialWorkspaces()->first()->id))
            ->where('provider', SocialPlatform::GOOGLE_BUSINESS)
            ->count());
    }
}
