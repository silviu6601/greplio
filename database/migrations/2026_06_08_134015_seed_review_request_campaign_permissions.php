<?php

use App\Models\TenantUser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private array $reviewRequestPermissions = [
        'tenancy: view review requests',
        'tenancy: manage review requests',
        'tenancy: send review requests',
        'tenancy: manage review request settings',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $this->createPermissions();
        $this->grantPermissionsToTenantAdminRole();
        $this->backfillDirectTenantUserPermissions();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', $this->reviewRequestPermissions)
            ->where('guard_name', 'web')
            ->pluck('id');

        if ($permissionIds->isEmpty()) {
            return;
        }

        DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function createPermissions(): void
    {
        $now = now();

        foreach ($this->reviewRequestPermissions as $permission) {
            DB::table('permissions')->updateOrInsert([
                'name' => $permission,
                'guard_name' => 'web',
            ], [
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function grantPermissionsToTenantAdminRole(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('name', $this->reviewRequestPermissions)
            ->where('guard_name', 'web')
            ->pluck('id');

        DB::table('roles')
            ->where('name', 'admin')
            ->where('is_tenant_role', true)
            ->pluck('id')
            ->each(function (int $roleId) use ($permissionIds): void {
                $permissionIds->each(fn (int $permissionId) => DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]));
            });
    }

    private function backfillDirectTenantUserPermissions(): void
    {
        $viewReviewsId = DB::table('permissions')
            ->where('name', 'tenancy: view reviews')
            ->where('guard_name', 'web')
            ->value('id');
        $manageReviewsId = DB::table('permissions')
            ->where('name', 'tenancy: manage reviews')
            ->where('guard_name', 'web')
            ->value('id');

        $reviewRequestPermissionIds = DB::table('permissions')
            ->whereIn('name', $this->reviewRequestPermissions)
            ->where('guard_name', 'web')
            ->pluck('id', 'name');

        if ($viewReviewsId !== null && isset($reviewRequestPermissionIds['tenancy: view review requests'])) {
            $this->copyDirectTenantUserPermission(
                (int) $viewReviewsId,
                (int) $reviewRequestPermissionIds['tenancy: view review requests'],
            );
        }

        if ($manageReviewsId === null) {
            return;
        }

        foreach ([
            'tenancy: manage review requests',
            'tenancy: send review requests',
            'tenancy: manage review request settings',
        ] as $permission) {
            if (isset($reviewRequestPermissionIds[$permission])) {
                $this->copyDirectTenantUserPermission((int) $manageReviewsId, (int) $reviewRequestPermissionIds[$permission]);
            }
        }
    }

    private function copyDirectTenantUserPermission(int $fromPermissionId, int $toPermissionId): void
    {
        DB::table('model_has_permissions')
            ->where('permission_id', $fromPermissionId)
            ->where('model_type', TenantUser::class)
            ->pluck('model_id')
            ->each(fn (int $tenantUserId) => DB::table('model_has_permissions')->insertOrIgnore([
                'permission_id' => $toPermissionId,
                'model_type' => TenantUser::class,
                'model_id' => $tenantUserId,
            ]));
    }
};
