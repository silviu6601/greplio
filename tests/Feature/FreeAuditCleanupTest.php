<?php

namespace Tests\Feature;

use App\Models\FreeAuditConnection;
use App\Models\Location;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\Prospects\FreeAuditConnectionService;
use Illuminate\Support\Str;
use Mockery;

class FreeAuditCleanupTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        FreeAuditConnection::query()->delete();
        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.free_audit.enabled', true);
    }

    public function test_unclaimed_expired_connection_is_disconnected(): void
    {
        $connection = $this->connection('team_abandoned', null, now()->subMinute());
        $client = Mockery::mock(BundleSocialClient::class);
        $client->shouldReceive('isConfigured')->once()->andReturn(true);
        $client->shouldReceive('disconnectGoogleBusinessAccount')
            ->once()
            ->with('team_abandoned');
        $this->app->instance(BundleSocialClient::class, $client);

        $cleaned = app(FreeAuditConnectionService::class)->cleanupExpired();

        $this->assertSame(1, $cleaned);
        $this->assertSame('cleaned_up', $connection->refresh()->status);
    }

    public function test_claimed_connection_survives_expiration(): void
    {
        $tenant = $this->createTenant();
        $location = Location::query()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Claimed HVAC Co.',
            'bundle_team_id' => 'team_claimed',
            'google_location_id' => 'locations/claimed',
            'google_connection_status' => 'connected',
        ]);
        $connection = $this->connection('team_claimed', $location->getKey(), now()->subMinute());

        $client = Mockery::mock(BundleSocialClient::class);
        $client->shouldReceive('isConfigured')->never();
        $client->shouldReceive('disconnectGoogleBusinessAccount')->never();
        $this->app->instance(BundleSocialClient::class, $client);

        $cleaned = app(FreeAuditConnectionService::class)->cleanupExpired();

        $this->assertSame(0, $cleaned);
        $this->assertSame('completed', $connection->refresh()->status);
        $this->assertSame($location->getKey(), $connection->refresh()->location_id);
    }

    public function test_managed_provider_team_is_never_disconnected(): void
    {
        $tenant = $this->createTenant();
        Location::query()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Managed HVAC Co.',
            'bundle_team_id' => 'team_managed',
            'google_location_id' => 'locations/managed',
            'google_connection_status' => 'connected',
        ]);
        $connection = $this->connection('team_managed', null, now()->subMinute());

        $client = Mockery::mock(BundleSocialClient::class);
        $client->shouldReceive('isConfigured')->never();
        $client->shouldReceive('disconnectGoogleBusinessAccount')->never();
        $this->app->instance(BundleSocialClient::class, $client);

        $cleaned = app(FreeAuditConnectionService::class)->cleanupExpired();

        $this->assertSame(0, $cleaned);
        $this->assertSame('cleaned_up', $connection->refresh()->status);
    }

    public function test_repeated_cleanup_is_safe(): void
    {
        $connection = $this->connection('team_repeat', null, now()->subMinute());
        $client = Mockery::mock(BundleSocialClient::class);
        $client->shouldReceive('isConfigured')->once()->andReturn(true);
        $client->shouldReceive('disconnectGoogleBusinessAccount')->once()->with('team_repeat');
        $this->app->instance(BundleSocialClient::class, $client);

        $service = app(FreeAuditConnectionService::class);
        $this->assertSame(1, $service->cleanupExpired());
        $this->assertSame(0, $service->cleanupExpired());
        $this->assertSame('cleaned_up', $connection->refresh()->status);
    }

    private function connection(string $teamId, ?int $locationId, mixed $expiresAt): FreeAuditConnection
    {
        return FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => $teamId,
            'tenant_id' => $locationId === null ? null : 1,
            'location_id' => $locationId,
            'claimed_business_name' => $locationId === null ? null : 'Claimed HVAC Co.',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'completed',
            'selected_channel_id' => 'locations/'.Str::random(8),
            'selected_channel_name' => 'Claimed HVAC Co.',
            'expires_at' => $expiresAt,
        ]);
    }
}
