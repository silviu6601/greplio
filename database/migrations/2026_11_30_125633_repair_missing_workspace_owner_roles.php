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
            ->whereNotNull('created_by')
            ->orderBy('id')
            ->each(function (Tenant $tenant) use ($adminRole): void {
                $tenantUser = TenantUser::query()
                    ->where('tenant_id', $tenant->getKey())
                    ->where('user_id', $tenant->created_by)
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
