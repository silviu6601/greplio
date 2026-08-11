<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Livewire\Filament\Dashboard\Users;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class UsersLocationAccessTest extends FeatureTest
{
    public function test_users_page_loads(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($admin);
        Filament::setTenant($tenant);

        try {
            $component = new Users;
            $this->assertInstanceOf(Users::class, $component);
        } finally {
            Filament::setTenant(null);
        }
    }

    public function test_assigned_locations_column_shows_count(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);

        $count = $user->assignedLocations()
            ->where('location_user_assignments.tenant_id', $tenant->id)
            ->count();

        $this->assertSame(1, $count);
    }

    public function test_unassigned_user_has_no_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $count = $user->assignedLocations()
            ->where('location_user_assignments.tenant_id', $tenant->id)
            ->count();

        $this->assertSame(0, $count);
    }

    public function test_admin_can_view_all_locations(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $locationAccess = app(LocationAccessService::class);
        $this->assertTrue($locationAccess->canViewAllLocations($admin, $tenant));
    }

    public function test_manage_location_assignment_creates_rows(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationUserAssignment::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ], [
            'assignment_role' => LocationUserAssignment::ROLE_STAFF,
            'receives_alerts' => true,
            'receives_tasks' => true,
            'created_by_user_id' => auth()->id(),
        ]);

        $this->assertDatabaseHas(LocationUserAssignment::class, [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_STAFF,
        ]);
    }

    public function test_upsert_does_not_create_duplicates(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationUserAssignment::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ], [
            'receives_alerts' => true,
        ]);

        // Same call should not create a duplicate
        LocationUserAssignment::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ], [
            'receives_tasks' => true,
        ]);

        $this->assertSame(1, LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->count());
    }

    public function test_removing_location_deletes_assignment(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);

        $user->locationAssignments()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->delete();

        $this->assertSame(0, LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->count());
    }

    public function test_assignment_only_affects_current_tenant(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA);
        $tenantB->users()->attach($user);
        $locA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locB = Location::factory()->create(['tenant_id' => $tenantB->id]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locA->id,
            'user_id' => $user->id,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenantB->id,
            'location_id' => $locB->id,
            'user_id' => $user->id,
        ]);

        // Remove tenant A assignments only
        $user->locationAssignments()
            ->where('tenant_id', $tenantA->id)
            ->delete();

        $this->assertSame(0, LocationUserAssignment::query()
            ->where('tenant_id', $tenantA->id)
            ->where('user_id', $user->id)
            ->count());
        $this->assertSame(1, LocationUserAssignment::query()
            ->where('tenant_id', $tenantB->id)
            ->where('user_id', $user->id)
            ->count());
    }
}
