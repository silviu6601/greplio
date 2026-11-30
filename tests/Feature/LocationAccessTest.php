<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Services\LocationAccessService;
use App\Services\TenantPermissionService;
use Illuminate\Auth\Access\AuthorizationException;

class LocationAccessTest extends FeatureTest
{
    public function test_a_member_can_be_assigned_to_multiple_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $first = Location::factory()->create(['tenant_id' => $tenant->id]);
        $second = Location::factory()->create(['tenant_id' => $tenant->id]);

        $service = app(LocationAccessService::class);
        $service->assign($user, $first);
        $service->assign($user, $second, LocationAccessLevel::VIEWER);

        $this->assertSame(2, $user->locations()->count());
        $this->assertTrue($service->canAccess($user, $first));
        $this->assertTrue($service->canAccess($user, $second));
        $this->assertSame('viewer', $user->locations()->whereKey($second->id)->first()?->pivot->access_level);
    }

    public function test_a_user_cannot_be_assigned_to_another_tenants_location(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $foreignLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->expectException(AuthorizationException::class);

        app(LocationAccessService::class)->assign($user, $foreignLocation);
    }

    public function test_members_only_see_assigned_locations_while_tenant_admins_see_all(): void
    {
        $tenant = $this->createTenant();
        $assigned = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Assigned']);
        Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Unassigned']);

        $member = $this->createUser($tenant);
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole(
            $tenant,
            $admin,
            TenancyPermissionConstants::ROLE_ADMIN,
        );

        $service = app(LocationAccessService::class);
        $service->assign($member, $assigned);

        $this->assertSame(['Assigned'], $service->visibleLocations($member, $tenant)->pluck('name')->all());
        $this->assertCount(2, $service->visibleLocations($admin, $tenant)->get());
    }

    public function test_users_outside_a_tenant_have_no_location_access(): void
    {
        $tenant = $this->createTenant();
        $outsider = $this->createUser();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $service = app(LocationAccessService::class);

        $this->assertFalse($service->canAccess($outsider, $location));
        $this->assertCount(0, $service->visibleLocations($outsider, $tenant)->get());
    }
}
