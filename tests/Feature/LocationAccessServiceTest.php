<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\Team;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TeamService;
use App\Services\TenantPermissionService;

class LocationAccessServiceTest extends FeatureTest
{
    public function test_hq_admin_can_access_all_tenant_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $locations = Location::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
        ]);
        $otherTenantLocation = Location::factory()->create();

        $ids = $this->service()->accessibleLocationIds($user, $tenant);

        $this->assertEqualsCanonicalizing($locations->pluck('id')->all(), $ids->all());
        $this->assertFalse($ids->contains($otherTenantLocation->id));
    }

    public function test_user_with_view_all_locations_permission_can_access_all_tenant_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $locations = Location::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
        ]);

        $ids = $this->service()->accessibleLocationIds($user, $tenant);

        $this->assertEqualsCanonicalizing($locations->pluck('id')->all(), $ids->all());
    }

    public function test_location_manager_assigned_to_one_location_only_accesses_that_location(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $assignedLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $unassignedLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $assignedLocation->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
        ]);

        $service = $this->service();

        $this->assertTrue($service->canAccessLocation($user, $tenant, $assignedLocation));
        $this->assertFalse($service->canAccessLocation($user, $tenant, $unassignedLocation));
        $this->assertSame([$assignedLocation->id], $service->accessibleLocationIds($user, $tenant)->all());
    }

    public function test_user_assigned_to_two_locations_sees_both(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $locations = Location::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
        ]);

        foreach ($locations as $location) {
            LocationUserAssignment::query()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'user_id' => $user->id,
            ]);
        }

        $this->assertEqualsCanonicalizing(
            $locations->pluck('id')->all(),
            $this->service()->accessibleLocationIds($user, $tenant)->all(),
        );
    }

    public function test_unassigned_tenant_user_sees_no_location_scoped_data(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->assertTrue($this->service()->accessibleLocationIds($user, $tenant)->isEmpty());
    }

    public function test_scope_query_to_accessible_locations_never_returns_cross_tenant_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $assignedLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        Location::factory()->create();

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $assignedLocation->id,
            'user_id' => $user->id,
        ]);

        $ids = $this->service()
            ->scopeQueryToAccessibleLocations(Location::query(), $user, $tenant, 'id')
            ->pluck('id');

        $this->assertSame([$assignedLocation->id], $ids->all());
    }

    public function test_user_inherits_location_access_through_assigned_team(): void
    {
        config(['app.teams_enabled' => true]);

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $team = Team::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        app(TeamService::class)->addUserToTeam($user, $team, $tenant);

        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'team_id' => $team->id,
            'assignment_role' => LocationUserAssignment::ROLE_REGIONAL_MANAGER,
        ]);

        $this->assertTrue($this->service()->canAccessLocation($user, $tenant, $location));
        $this->assertSame([$location->id], $this->service()->accessibleLocationIds($user, $tenant)->all());
    }

    private function service(): LocationAccessService
    {
        return app(LocationAccessService::class);
    }
}
