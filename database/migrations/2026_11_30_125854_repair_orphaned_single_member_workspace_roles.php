<?php

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\TenantPermissionService;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $adminRole = Role::query()
            ->where('name', 'admin')
            ->where('is_tenant_role', true)
            ->first();

        if ($adminRole === null) {
            return;
        }

        Tenant::query()
            ->orderBy('id')
            ->each(function (Tenant $tenant) use ($adminRole): void {
                if ($tenant->users()->count() !== 1) {
                    return;
                }

                $tenantUser = TenantUser::query()
                    ->where('tenant_id', $tenant->getKey())
                    ->first();

                if ($tenantUser === null || $tenantUser->roles()->exists()) {
                    return;
                }

                $tenantUser->assignRole($adminRole);
            });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        TenantPermissionService::flushCache();
    }

    public function down(): void
    {
        // Corrective owner-role backfill is intentionally irreversible.
    }
};
