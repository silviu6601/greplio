<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialConnectionService;

class SocialProviderFailureTest extends FeatureTest
{
    public function test_reconcile_failure_preserves_existing_local_state(): void
    {
        $location = Location::factory()->create();
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_team_id' => 'team_existing',
            'status' => 'active',
        ]);

        $client = new class implements BundleSocialClientInterface
        {
            public function createTeam(array $payload): array
            {
                return ['id' => 'team_new'];
            }

            public function getTeam(string $teamId): array
            {
                throw new BundleSocialClientException('Synthetic provider failure');
            }

            public function listTeams(): array
            {
                return [];
            }

            public function createPortalLink(array $payload): array
            {
                return ['url' => 'https://example.test'];
            }

            public function copySocialAccounts(array $payload): array
            {
                return [];
            }

            public function setChannel(array $payload): array
            {
                return $payload;
            }

            public function unsetChannel(array $payload): array
            {
                return $payload;
            }

            public function disconnect(array $payload): array
            {
                return $payload;
            }

            public function verifyWebhookSignature(string $rawPayload, string $signature): bool
            {
                return false;
            }
        };

        $this->app->instance(BundleSocialClientInterface::class, $client);

        $this->expectException(BundleSocialClientException::class);

        app(SocialConnectionService::class)->reconcileWorkspace($workspace);

        $this->assertSame('team_existing', $workspace->fresh()->external_team_id);
        $this->assertSame('active', $workspace->fresh()->status);
    }
}
