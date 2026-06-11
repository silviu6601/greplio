<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\RolesAndPermissionsSeeder;

class GreplioTenantRolesAndPermissionsSeederTest extends FeatureTest
{
    public function test_tenant_owner_role_receives_core_greplio_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $role = Role::query()
            ->where('name', TenancyPermissionConstants::TENANT_CREATOR_ROLE)
            ->where('is_tenant_role', true)
            ->firstOrFail();

        foreach (TenancyPermissionConstants::ownerPermissions() as $permission) {
            $this->assertDatabaseHas('permissions', [
                'name' => $permission,
                'guard_name' => 'web',
            ]);
            $this->assertTrue($role->hasPermissionTo($permission), $permission);
        }
    }

    public function test_default_greplio_tenant_roles_are_seeded_without_app_admin_permissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (array_keys(TenancyPermissionConstants::defaultTenantRolePermissions()) as $roleName) {
            $role = Role::query()
                ->where('name', $roleName)
                ->where('is_tenant_role', true)
                ->first();

            $this->assertNotNull($role, $roleName);
        }

        $this->assertDatabaseMissing('role_has_permissions', [
            'permission_id' => Permission::query()->where('name', 'view users')->value('id'),
            'role_id' => Role::query()
                ->where('name', TenancyPermissionConstants::TENANT_CREATOR_ROLE)
                ->where('is_tenant_role', true)
                ->value('id'),
        ]);
    }
}
