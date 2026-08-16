<?php

namespace Tests\Feature;

use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialWorkspaceResetService;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;

class SocialWorkspaceResetTest extends FeatureTest
{
    public function test_reset_one_location_preserves_other_location_workspace(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $locationA = Location::factory()->create();
        $locationB = Location::factory()->create();
        $workspaceA = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($locationA);
        $workspaceB = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($locationB);
        $client->addConnectedAccount(
            $workspaceA->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user-1',
            'accounts/1',
            [['id' => 'channel_a', 'name' => 'Location A']],
            'channel_a',
        );

        app(SocialWorkspaceResetService::class)->resetLocation($locationA);

        $this->assertDatabaseMissing('social_workspaces', ['id' => $workspaceA->id]);
        $this->assertDatabaseHas('social_workspaces', ['id' => $workspaceB->id]);
        $this->assertDatabaseHas('locations', ['id' => $locationA->id]);
        $this->assertDatabaseHas('locations', ['id' => $locationB->id]);
    }
}
