<?php

namespace Tests\Feature;

use App\Models\FreeAuditConnection;
use App\Models\ProspectReport;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\FreeAuditClaimService;
use Illuminate\Support\Str;
use Mockery;

class FreeAuditClaimTest extends FeatureTest
{
    public function test_completed_free_audit_is_claimed_into_the_users_workspace(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');

        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_claim_1',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'completed',
            'selected_channel_id' => 'locations/901',
            'selected_channel_name' => 'Claimed HVAC Co.',
            'selected_channel_address' => '500 Test Ave, Austin, TX 78701, USA',
            'expires_at' => now()->addMinutes(30),
        ]);
        $report = ProspectReport::query()->create([
            'uuid' => (string) Str::uuid(),
            'prospect_search_id' => null,
            'listing_key' => 'connected:'.$connection->uuid,
            'business_name' => 'Claimed HVAC Co.',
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

        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('refresh')
            ->once()
            ->andThrow(new ProfileOptimizationException('location_disconnected', 'Provider read is not part of this claim test.'));
        $this->app->instance(GoogleProfileReadService::class, $profiles);

        session()->put('free_audit_conversion', [
            'connection_uuid' => $connection->uuid,
            'team_id' => $connection->team_id,
            'channel_id' => $connection->selected_channel_id,
            'business_name' => $connection->selected_channel_name,
            'selected_at' => now()->toIso8601String(),
        ]);

        $location = app(FreeAuditClaimService::class)->claim($user, $tenant);

        $this->assertSame('Claimed HVAC Co.', $location->name);
        $this->assertSame($connection->team_id, $location->bundle_team_id);
        $this->assertSame($connection->selected_channel_id, $location->google_location_id);
        $this->assertSame('connected', $location->google_connection_status);
        $this->assertTrue(app(LocationAccessService::class)->canManage($user, $location));
        $this->assertSame($tenant->getKey(), $connection->refresh()->tenant_id);
        $this->assertSame($location->getKey(), $connection->refresh()->location_id);
        $this->assertSame($location->getKey(), (int) session('free_audit_conversion.location_id'));
        $this->assertNotNull($report->refresh()->source_metadata);
    }
}
