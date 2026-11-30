<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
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

    public function test_dashboard_uses_visible_locations_for_non_admin_members(): void
    {
        $tenant = $this->createTenant();
        $member = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $member, TenancyPermissionConstants::ROLE_LOCATION_MANAGER);

        $assigned = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Assigned']);
        Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Unassigned']);
        app(LocationAccessService::class)->assign($member, $assigned, LocationAccessLevel::MANAGER);

        $this->actingAs($member);

        $this->get(Dashboard::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Assigned')
            ->assertDontSee('Unassigned');
    }

    public function test_managers_can_change_a_location_while_viewers_cannot(): void
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $viewer = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $service = app(LocationAccessService::class);
        $service->assign($manager, $location, LocationAccessLevel::MANAGER);
        $service->assign($viewer, $location, LocationAccessLevel::VIEWER);

        $this->assertTrue($service->canManage($manager, $location));
        $this->assertFalse($service->canManage($viewer, $location));
        $this->assertSame(LocationAccessLevel::MANAGER, $service->accessLevel($manager, $location));
        $this->assertSame(LocationAccessLevel::VIEWER, $service->accessLevel($viewer, $location));
    }

    public function test_location_creation_requires_the_workspace_create_permission(): void
    {
        $tenant = $this->createTenant();
        $member = $this->createUser($tenant);
        $admin = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $service = app(LocationAccessService::class);

        $this->assertFalse($service->canCreate($member, $tenant));
        $this->assertTrue($service->canCreate($admin, $tenant));
    }
}
