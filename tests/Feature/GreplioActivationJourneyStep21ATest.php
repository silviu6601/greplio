<?php

namespace Tests\Feature;

use App\Constants\GreplioActivationStage;
use App\Constants\GreplioGoLiveState;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationInitialSetupSyncRun;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Activation\GreplioActivationJourneyService;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use App\Services\TenantPermissionService;
use Mockery;

class GreplioActivationJourneyStep21ATest extends FeatureTest
{
    public function test_new_account_without_business_is_account_ready_with_single_cta(): void
    {
        [$tenant, $user] = $this->adminFixture();

        $journey = app(GreplioActivationJourneyService::class)->journeyFor($tenant, $user);

        $this->assertTrue($journey['available']);
        $this->assertSame(GreplioActivationStage::ACCOUNT_READY, $journey['stage']);
        $this->assertFalse($journey['is_complete']);
        $this->assertSame('add_business', $journey['primary_cta']['key']);
        $this->assertSame(LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant), $journey['primary_cta']['url']);
        $this->assertTrue($journey['notifications_optional']);
        $this->assertArrayNotHasKey('percent', $journey);
    }

    public function test_business_without_google_connection_pending(): void
    {
        [$tenant, $user] = $this->adminFixture();
        $this->activeLocation($tenant, 'Bistro');

        $journey = $this->journey($tenant, $user);

        $this->assertSame(GreplioActivationStage::GOOGLE_CONNECTION_PENDING, $journey['stage']);
        $this->assertSame('connect_google', $journey['primary_cta']['key']);
        $this->assertSame('business_created', $journey['completed'][1]['key']);
        $this->assertCount(2, $journey['completed']);
    }

    public function test_google_connected_but_sync_not_started(): void
    {
        [$tenant, $user] = $this->managerFixture();
        $location = $this->activeLocation($tenant, 'Bistro');
        $this->fakeConnectedGoogle();

        $journey = $this->journey($tenant, $user);

        $this->assertSame(GreplioActivationStage::GOOGLE_CONNECTED, $journey['stage']);
        $this->assertSame('queued', $journey['sync_state']);
    }

    public function test_initial_sync_running_when_setup_run_dispatched_recently(): void
    {
        [$tenant, $user] = $this->managerFixture();
        $location = $this->activeLocation($tenant, 'Bistro');
        $this->fakeConnectedGoogle();
        LocationInitialSetupSyncRun::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'trigger_source' => 'test',
            'status' => 'dispatched',
            'dispatched_count' => 1,
            'skipped_count' => 0,
            'duplicate_skipped_count' => 0,
        ]);

        $journey = $this->journey($tenant, $user);

        $this->assertSame(GreplioActivationStage::INITIAL_SYNC_RUNNING, $journey['stage']);
        $this->assertSame('running', $journey['sync_state']);
    }

    public function test_sync_complete_without_findings(): void
    {
        [$tenant, $user] = $this->managerFixture();
        $location = $this->activeLocation($tenant, 'Bistro');
        $this->fakeConnectedGoogle();
        $this->syncEvidence($location);

        $journey = $this->journey($tenant, $user);

        $this->assertSame(GreplioActivationStage::INITIAL_SYNC_COMPLETE, $journey['stage']);
        $this->assertSame('complete', $journey['sync_state']);
        $this->assertSame('findings', $journey['primary_cta']['key']);
    }

    public function test_real_findings_available_from_critical_unanswered_review(): void
    {
        [$tenant, $user] = $this->managerFixture();
        $location = $this->activeLocation($tenant, 'Bistro');
        $this->fakeConnectedGoogle();
        $this->syncEvidence($location);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
        ]);

        $journey = $this->journey($tenant, $user);

        $this->assertSame(GreplioActivationStage::REAL_FINDINGS_AVAILABLE, $journey['stage']);
        $this->assertSame(1, $journey['findings_count']);
        $this->assertSame('first_finding', $journey['primary_cta']['key']);
    }

    public function test_first_action_prepared_from_reply_draft(): void
    {
        [$tenant, $user] = $this->managerFixture();
        $location = $this->activeLocation($tenant, 'Bistro');
        $this->fakeConnectedGoogle();
        $this->syncEvidence($location);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
        ]);

        $journey = $this->journey($tenant, $user);

        $this->assertSame(GreplioActivationStage::FIRST_ACTION_PREPARED, $journey['stage']);
        $this->assertSame(1, $journey['prepared_actions_count']);
        $this->assertSame('first_action', $journey['primary_cta']['key']);
    }

    public function test_ready_to_go_live_does_not_require_notifications(): void
    {
        [$tenant, $user] = $this->adminFixture();
        $location = $this->activeLocation($tenant, 'Bistro');
        $this->fakeConnectedGoogle();
        $this->syncEvidence($location);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'is_risky' => true,
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => Review::query()->where('tenant_id', $tenant->id)->firstOrFail()->id,
        ]);
        $tenant->update(['operations_default_owner_user_id' => $user->id]);

        $journey = $this->journey($tenant->refresh(), $user);

        $this->assertFalse($journey['notifications_configured']);
        $this->assertTrue($journey['notifications_optional']);
        $this->assertSame(GreplioActivationStage::READY_TO_GO_LIVE, $journey['stage']);
        $this->assertSame('go_live', $journey['primary_cta']['key']);
    }

    public function test_live_state_completes_journey(): void
    {
        [$tenant, $user] = $this->adminFixture();
        $this->activeLocation($tenant, 'Bistro');
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'activation_completed_at' => now(),
        ]);

        $journey = $this->journey($tenant->refresh(), $user);

        $this->assertSame(GreplioActivationStage::LIVE, $journey['stage']);
        $this->assertTrue($journey['is_complete']);
        $this->assertSame('live', end($journey['completed'])['key']);
    }

    public function test_demo_tenant_returns_demo_journey_with_real_business_cta(): void
    {
        [$tenant, $user] = $this->adminFixture();
        $demo = Tenant::factory()->create(['is_demo' => true, 'name' => 'Sample Business (Demo)']);
        $user->tenants()->attach($demo);

        $journey = $this->journey($demo, $user);

        $this->assertTrue($journey['is_demo']);
        $this->assertSame(GreplioActivationStage::DEMO_EXPLORATION, $journey['stage']);
        $this->assertSame('set_up_real_business', $journey['primary_cta']['key']);
        $this->assertSame(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant), $journey['primary_cta']['url']);
    }

    public function test_multi_location_portfolio_uses_business_level_journey(): void
    {
        [$tenant, $user] = $this->adminFixture();
        $this->activeLocation($tenant, 'Location A');
        $this->activeLocation($tenant, 'Location B');

        $journey = $this->journey($tenant, $user);

        $this->assertSame(GreplioActivationStage::GOOGLE_CONNECTION_PENDING, $journey['stage']);
        $this->assertSame('business_created', $journey['completed'][1]['key']);
    }

    public function test_tenant_isolation_no_cross_tenant_leak(): void
    {
        [$tenantA, $userA] = $this->adminFixture();
        $tenantB = $this->createTenant();
        $this->activeLocation($tenantA, 'A Bistro');
        $this->activeLocation($tenantB, 'B Clinic');

        $journeyA = $this->journey($tenantA, $userA);

        $this->assertSame('business_created', $journeyA['completed'][1]['key']);
        $this->assertStringNotContainsString('B Clinic', json_encode($journeyA, JSON_THROW_ON_ERROR));
        $this->assertFalse($userA->canAccessTenant($tenantB));
    }

    private function journey(Tenant $tenant, $user): array
    {
        return app(GreplioActivationJourneyService::class)->journeyFor($tenant, $user);
    }

    private function activeLocation(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function syncEvidence(Location $location): void
    {
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'synced_at' => now()->subHour(),
        ]);
    }

    private function fakeConnectedGoogle(): void
    {
        $mock = Mockery::mock(BundleGoogleBusinessConnectionService::class);
        $mock->shouldReceive('forLocation')->andReturn([
            'connected' => true,
            'conflict' => false,
            'team_id' => 'team-demo-test',
            'account_id' => 'account-demo-test',
            'channel_id' => 'channel-demo-test',
            'reason' => null,
        ]);
        $this->app->instance(BundleGoogleBusinessConnectionService::class, $mock);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function adminFixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $user];
    }

    /**
     * Owner-capable user without review-management rights so go-live
     * readiness stays incomplete while intermediate journey states are
     * exercised.
     *
     * @return array{0: Tenant, 1: User}
     */
    private function managerFixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        return [$tenant, $user];
    }
}
