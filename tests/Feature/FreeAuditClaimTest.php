<?php

namespace Tests\Feature;

use App\Jobs\PrepareConnectedLocation;
use App\Listeners\User\ClaimFreeAuditOnLogin;
use App\Models\FreeAuditConnection;
use App\Models\GrowthOpportunityDecision;
use App\Models\ProfileSnapshot;
use App\Models\ProspectReport;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\FreeAuditClaimService;
use App\Services\Prospects\ProspectIntelligenceException;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;

class FreeAuditClaimTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        // What follows a connection runs on the queue and is covered by LocationAnalysisTest.
        Queue::fake();
    }

    public function test_completed_free_audit_is_claimed_into_the_users_workspace(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_claim_1', 'Claimed HVAC Co.');
        $report = $this->completedReport($connection, 'Claimed HVAC Co.');

        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('refresh')
            ->once()
            ->andReturn(new ProfileSnapshot([
                'uuid' => (string) Str::uuid(),
                'provider' => 'bundle_social',
                'status' => 'completed',
                'normalized' => ['business_name' => 'Claimed HVAC Co.', 'service_items' => []],
                'captured_at' => now(),
            ]));
        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->putConversion($connection);

        $location = app(FreeAuditClaimService::class)->claim($user, $tenant);

        $this->assertSame('Claimed HVAC Co.', $location->name);
        $this->assertSame($connection->team_id, $location->bundle_team_id);
        $this->assertSame($connection->selected_channel_id, $location->google_location_id);
        $this->assertSame('connected', $location->google_connection_status);
        $this->assertNotNull($location->google_connected_at);
        $this->assertTrue(app(LocationAccessService::class)->canManage($user, $location));
        $this->assertSame($tenant->getKey(), $connection->refresh()->tenant_id);
        $this->assertSame($location->getKey(), $connection->refresh()->location_id);
        $this->assertSame($location->getKey(), (int) session('free_audit_conversion.location_id'));
        Queue::assertPushed(PrepareConnectedLocation::class);
    }

    public function test_temporary_provider_read_failure_keeps_a_valid_claim_in_connecting_state(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_read_failure', 'Read Failure HVAC Co.');
        $this->completedReport($connection, 'Read Failure HVAC Co.');

        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('refresh')
            ->once()
            ->andThrow(new ProfileOptimizationException('location_read_failed', 'Temporary provider failure.'));
        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->putConversion($connection);

        $location = app(FreeAuditClaimService::class)->claim($user, $tenant);

        $this->assertSame('connecting', $location->refresh()->google_connection_status);
        $this->assertNull($location->refresh()->google_connected_at);
        $this->assertSame($tenant->getKey(), $connection->refresh()->tenant_id);
        $this->assertSame($location->getKey(), $connection->refresh()->location_id);
    }

    public function test_repeated_claim_is_idempotent_for_the_same_tenant_and_location(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_idempotent', 'Idempotent HVAC Co.');
        $this->completedReport($connection, 'Idempotent HVAC Co.');
        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('refresh')->once()->andReturn(new ProfileSnapshot([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['business_name' => 'Idempotent HVAC Co.', 'service_items' => []],
            'captured_at' => now(),
        ]));
        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->putConversion($connection);

        $first = app(FreeAuditClaimService::class)->claim($user, $tenant);
        $second = app(FreeAuditClaimService::class)->claim($user, $tenant);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, $tenant->locations()->count());
    }

    public function test_wrong_channel_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_wrong_channel', 'Wrong Channel HVAC Co.');
        $this->completedReport($connection, 'Wrong Channel HVAC Co.');
        session()->put('free_audit_conversion', [
            'connection_uuid' => $connection->uuid,
            'team_id' => $connection->team_id,
            'channel_id' => 'locations/different-channel',
            'business_name' => $connection->selected_channel_name,
        ]);

        $this->expectException(ProspectIntelligenceException::class);
        app(FreeAuditClaimService::class)->claim($user, $tenant);
    }

    public function test_expired_unclaimed_connection_is_rejected_under_lock(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_expired_claim', 'Expired Claim HVAC Co.');
        $connection->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->completedReport($connection, 'Expired Claim HVAC Co.');
        $this->putConversion($connection);

        try {
            app(FreeAuditClaimService::class)->claim($user, $tenant);
            $this->fail('Expected an expired connection claim to be rejected.');
        } catch (ProspectIntelligenceException $exception) {
            $this->assertSame('connection_expired', $exception->category);
        }

        $this->assertSame(0, $tenant->locations()->count());
    }

    public function test_already_claimed_connection_survives_expiry(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_claimed_expiry', 'Claimed Expiry HVAC Co.');
        $this->completedReport($connection, 'Claimed Expiry HVAC Co.');
        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('refresh')->once()->andReturn(new ProfileSnapshot([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['business_name' => 'Claimed Expiry HVAC Co.', 'service_items' => []],
            'captured_at' => now(),
        ]));
        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->putConversion($connection);

        $first = app(FreeAuditClaimService::class)->claim($user, $tenant);
        $connection->forceFill(['expires_at' => now()->subMinute()])->save();
        $second = app(FreeAuditClaimService::class)->claim($user, $tenant);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, $tenant->locations()->count());
    }

    public function test_cross_tenant_claim_is_rejected(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA);
        $this->giveTenantRole($tenantA, $user, 'admin');
        $connection = $this->completedConnection('team_cross_tenant', 'Cross Tenant HVAC Co.');
        $this->completedReport($connection, 'Cross Tenant HVAC Co.');
        $this->putConversion($connection);

        $this->expectException(ProspectIntelligenceException::class);
        app(FreeAuditClaimService::class)->claim($user, $tenantB);
    }

    public function test_team_service_decisions_are_adopted_into_the_managed_location(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_adopt', 'Adopt HVAC Co.');
        $this->completedReport($connection, 'Adopt HVAC Co.');
        $businessKey = hash('sha256', 'name:adopt hvac co.|');
        GrowthOpportunityDecision::query()->create([
            'team_id' => 'team_adopt',
            'scope_key' => 'team:team_adopt',
            'business_key' => $businessKey,
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Repair',
            'decision' => GrowthOpportunityDecision::YES,
            'decided_at' => now(),
        ]);
        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('refresh')->once()->andReturn(new ProfileSnapshot([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['business_name' => 'Adopt HVAC Co.', 'service_items' => []],
            'captured_at' => now(),
        ]));
        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->putConversion($connection);

        $location = app(FreeAuditClaimService::class)->claim($user, $tenant);

        $this->assertDatabaseHas('growth_opportunity_decisions', [
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => $businessKey,
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Repair',
            'decision' => GrowthOpportunityDecision::YES,
        ]);
    }

    public function test_existing_user_login_claims_the_pending_conversion(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $connection = $this->completedConnection('team_login_claim', 'Login Claim HVAC Co.');
        $this->completedReport($connection, 'Login Claim HVAC Co.');
        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('refresh')->once()->andReturn(new ProfileSnapshot([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => ['business_name' => 'Login Claim HVAC Co.', 'service_items' => []],
            'captured_at' => now(),
        ]));
        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->putConversion($connection);

        app(ClaimFreeAuditOnLogin::class)->handle(new Login('web', $user, false));

        $this->assertSame($tenant->getKey(), $connection->refresh()->tenant_id);
        $this->assertNotNull($connection->refresh()->location_id);
        $this->assertSame(1, $tenant->locations()->count());
    }

    private function completedConnection(string $teamId, string $name): FreeAuditConnection
    {
        return FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => $teamId,
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'completed',
            'selected_channel_id' => 'locations/'.Str::random(8),
            'selected_channel_name' => $name,
            'selected_channel_address' => '500 Test Ave, Austin, TX 78701, USA',
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    private function completedReport(FreeAuditConnection $connection, string $name): ProspectReport
    {
        return ProspectReport::query()->create([
            'uuid' => (string) Str::uuid(),
            'prospect_search_id' => null,
            'listing_key' => 'connected:'.$connection->uuid,
            'business_name' => $name,
            'category' => 'HVAC contractor',
            'identity_verification' => 'authorized_google',
            'audit_mode' => 'connected',
            'connection_id' => $connection->getKey(),
            'status' => 'completed',
            'summary' => 'Authorized review.',
            'public_token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(1),
            'analysis_status' => 'deterministic',
            'source_metadata' => ['connected_audit' => true],
        ]);
    }

    private function putConversion(FreeAuditConnection $connection): void
    {
        session()->put('free_audit_conversion', [
            'connection_uuid' => $connection->uuid,
            'team_id' => $connection->team_id,
            'channel_id' => $connection->selected_channel_id,
            'business_name' => $connection->selected_channel_name,
            'selected_at' => now()->toIso8601String(),
        ]);
    }
}
