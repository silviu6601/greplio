<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\BundleSocialClientSelector;
use App\Services\Greplio\BundleSocial\BundleSocialWorkspaceResolver;
use App\Services\Greplio\BundleSocial\HttpBundleSocialClient;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;

class BundleSocialClientResolutionTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_real_provider_enabled_local_environment_selects_http_client(): void
    {
        $class = BundleSocialClientSelector::resolve('auto', true, 'local');

        $this->assertSame(HttpBundleSocialClient::class, $class);
    }

    public function test_testing_environment_selects_array_client_unless_explicitly_overridden(): void
    {
        $class = BundleSocialClientSelector::resolve('auto', true, 'testing');

        $this->assertSame(ArrayBundleSocialClient::class, $class);
        $this->assertSame(ArrayBundleSocialClient::class, get_class(app(BundleSocialClientInterface::class)));
    }

    public function test_explicit_fake_mode_selects_array_client_in_local(): void
    {
        $class = BundleSocialClientSelector::resolve('fake', true, 'local');

        $this->assertSame(ArrayBundleSocialClient::class, $class);
    }

    public function test_fake_style_workspace_is_repaired_by_canonical_resolver(): void
    {
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);

        $location = Location::factory()->create();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $workspace->update([
            'external_team_id' => 'team_9999',
            'metadata' => ['source' => 'phase_b_ensure_primary'],
        ]);

        $repaired = app(BundleSocialWorkspaceResolver::class)->forLocation($location);

        $this->assertNotSame('team_9999', $repaired->external_team_id);
        $this->assertSame('bundle_social_workspace_repair', $repaired->metadata['source']);
        $this->assertSame(1, $location->socialWorkspaces()->count());
    }
}
