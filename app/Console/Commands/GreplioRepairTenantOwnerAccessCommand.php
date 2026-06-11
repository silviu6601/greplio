<?php

namespace App\Console\Commands;

use App\Constants\TenancyPermissionConstants;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;

#[Signature('greplio:repair-tenant-owner-access {--email= : Limit to tenants owned/subscribed by this user email} {--tenant= : Limit to tenant id, uuid, domain, or name} {--dry-run=true : Preview only} {--execute : Write missing role/permissions} {--json : Emit machine-readable JSON}')]
#[Description('Safely backfill Greplio tenant owner dashboard access without overwriting custom tenant roles.')]
class GreplioRepairTenantOwnerAccessCommand extends Command
{
    public function handle(TenantPermissionService $tenantPermissionService): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;

        $this->ensurePermissions($execute);
        $role = $this->ensureOwnerRole($execute);
        $plans = [];

        foreach ($this->tenants() as $tenant) {
            $owner = $this->owner($tenant);

            if ($owner === null) {
                $plans[] = [
                    'tenant' => $this->tenantPayload($tenant),
                    'owner_user_id' => null,
                    'changes' => ['owner_not_found'],
                ];

                continue;
            }

            $tenantUser = $owner->tenants()->whereKey($tenant->id)->first()?->pivot;
            $roles = $tenantPermissionService->getTenantUserRoles($tenant, $owner);
            $missingPermissions = collect(TenancyPermissionConstants::ownerPermissions())
                ->reject(fn (string $permission): bool => $tenantPermissionService->tenantUserHasPermissionTo($tenant, $owner, $permission))
                ->values()
                ->all();
            $changes = [];

            if (! in_array(TenancyPermissionConstants::TENANT_CREATOR_ROLE, $roles, true)) {
                $changes[] = 'assign_owner_role';
            }

            if ($missingPermissions !== []) {
                $changes[] = 'repair_owner_role_permissions';
            }

            if ($execute && $tenantUser !== null) {
                $role = $this->ensureOwnerRole(true);
                $tenantUser->assignRole($role);
                $role->givePermissionTo(TenancyPermissionConstants::ownerPermissions());
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                TenantPermissionService::flushCache();
            }

            $plans[] = [
                'tenant' => $this->tenantPayload($tenant),
                'owner_user_id' => $owner->id,
                'owner_email' => $owner->email,
                'current_roles' => $roles,
                'missing_permissions' => $missingPermissions,
                'changes' => $changes,
            ];
        }

        $payload = [
            'dry_run' => $dryRun,
            'execute' => $execute,
            'owner_role' => $role?->name ?? TenancyPermissionConstants::TENANT_CREATOR_ROLE,
            'plans' => $plans,
        ];

        $this->line(json_encode($payload, JSON_PRETTY_PRINT) ?: '{}');

        return self::SUCCESS;
    }

    private function ensurePermissions(bool $write): void
    {
        if (! $write) {
            return;
        }

        foreach (TenancyPermissionConstants::allTenantPermissions() as $permission) {
            Permission::findOrCreate($permission);
        }
    }

    private function ensureOwnerRole(bool $write): ?Role
    {
        $query = Role::query()
            ->where('name', TenancyPermissionConstants::TENANT_CREATOR_ROLE)
            ->where('is_tenant_role', true)
            ->whereNull('tenant_id');

        $role = $query->first();

        if ($role === null && $write) {
            $role = Role::query()->create([
                'name' => TenancyPermissionConstants::TENANT_CREATOR_ROLE,
                'guard_name' => 'web',
                'is_tenant_role' => true,
            ]);
        }

        if ($role !== null && $write) {
            $role->givePermissionTo(TenancyPermissionConstants::ownerPermissions());
        }

        return $role;
    }

    /**
     * @return iterable<int, Tenant>
     */
    private function tenants(): iterable
    {
        return Tenant::query()
            ->when(filled($this->option('tenant')), function ($query): void {
                $identifier = (string) $this->option('tenant');
                $query->where(function ($query) use ($identifier): void {
                    $query->whereKey($identifier)
                        ->orWhere('uuid', $identifier)
                        ->orWhere('domain', $identifier)
                        ->orWhere('name', $identifier);
                });
            })
            ->when(filled($this->option('email')), function ($query): void {
                $email = (string) $this->option('email');
                $query->where(function ($query) use ($email): void {
                    $query->whereHas('users', fn ($query) => $query->where('email', $email))
                        ->orWhereHas('subscriptions.user', fn ($query) => $query->where('email', $email));
                });
            })
            ->orderBy('id')
            ->get();
    }

    private function owner(Tenant $tenant): ?User
    {
        if ($tenant->created_by !== null) {
            $owner = User::query()->find($tenant->created_by);

            if ($owner !== null && $owner->tenants()->whereKey($tenant->id)->exists()) {
                return $owner;
            }
        }

        $subscriber = $tenant->subscriptions()->latest('created_at')->first()?->user;

        if ($subscriber !== null && $subscriber->tenants()->whereKey($tenant->id)->exists()) {
            return $subscriber;
        }

        return $tenant->users()->orderBy('users.id')->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantPayload(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'uuid' => $tenant->uuid,
            'name' => $tenant->name,
        ];
    }
}
