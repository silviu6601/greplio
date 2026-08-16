<?php

namespace Tests\Feature;

use App\Constants\SocialPlatform;
use App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use Illuminate\Support\Facades\URL;

class SocialPortalRedirectTest extends FeatureTest
{
    public function test_portal_uses_tenant_specific_social_destinations_route_not_env_fallback(): void
    {
        config()->set('services.bundle_social.redirect_url', 'https://dev.greplio.com/dashboard');
        URL::forceRootUrl('https://dev.greplio.com');

        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $client = new class implements BundleSocialClientInterface
        {
            public array $portalPayload = [];

            public function createTeam(array $payload): array
            {
                return ['id' => 'team_test', 'name' => $payload['name'] ?? 'test'];
            }

            public function getTeam(string $teamId): array
            {
                return ['id' => $teamId, 'socialAccounts' => []];
            }

            public function listTeams(): array
            {
                return [];
            }

            public function createPortalLink(array $payload): array
            {
                $this->portalPayload = $payload;

                return ['url' => 'https://bundle.social.test/connect'];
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

        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $expected = SocialDestinationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);

        app(SocialConnectionService::class)->createPortalLink(
            $workspace,
            SocialPlatform::GOOGLE_BUSINESS,
            $expected,
        );

        $this->assertSame($expected, $client->portalPayload['redirectUrl']);
        $this->assertNotSame('https://dev.greplio.com/dashboard', $client->portalPayload['redirectUrl']);
        $this->assertStringContainsString('/social-destinations', $expected);
    }
}
