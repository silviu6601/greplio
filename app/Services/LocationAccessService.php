<?php

namespace App\Services;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Minimal location-level access for the multi-location foundation.
 *
 * Tenant owners/admins keep access to every location in their workspace.
 * Members without the tenant admin role only see the locations assigned to
 * them. A user can never be assigned to a location outside their tenant.
 */
class LocationAccessService
{
    public function __construct(private readonly TenantPermissionService $tenantPermissions) {}

    /**
     * @throws AuthorizationException
     */
    public function assign(User $user, Location $location, LocationAccessLevel $level = LocationAccessLevel::MANAGER): void
    {
        $tenant = $location->tenant;

        if (! $tenant instanceof Tenant || ! $user->canAccessTenant($tenant)) {
            throw new AuthorizationException(__('Users can only be assigned to locations in their own workspace.'));
        }

        $location->users()->syncWithoutDetaching([
            $user->getKey() => [
                'tenant_id' => $tenant->getKey(),
                'access_level' => $level->value,
            ],
        ]);
    }

    public function revoke(User $user, Location $location): void
    {
        $location->users()->detach($user->getKey());
    }

    public function canAccess(User $user, Location $location): bool
    {
        $tenant = $location->tenant;

        if (! $tenant instanceof Tenant || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        if ($this->isTenantAdmin($user, $tenant)) {
            return true;
        }

        return $location->users()->whereKey($user->getKey())->exists();
    }

    public function canCreate(User $user, ?Tenant $tenant): bool
    {
        return $tenant instanceof Tenant
            && $this->tenantPermissions->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            );
    }

    public function canManage(User $user, Location $location): bool
    {
        if (! $this->canAccess($user, $location)) {
            return false;
        }

        $tenant = $location->tenant;

        if (! $tenant instanceof Tenant) {
            return false;
        }

        if ($this->isTenantAdmin($user, $tenant)) {
            return true;
        }

        return $location->users()
            ->whereKey($user->getKey())
            ->wherePivot('access_level', LocationAccessLevel::MANAGER->value)
            ->exists();
    }

    public function canRemove(User $user, Location $location): bool
    {
        $tenant = $location->tenant;

        return $tenant instanceof Tenant
            && $this->canManage($user, $location)
            && $this->tenantPermissions->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS,
            );
    }

    public function canManageAssignments(User $user, ?Tenant $tenant): bool
    {
        return $tenant instanceof Tenant
            && $this->tenantPermissions->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
            );
    }

    public function accessLevel(User $user, Location $location): ?LocationAccessLevel
    {
        $tenant = $location->tenant;

        if (! $tenant instanceof Tenant || ! $this->canAccess($user, $location)) {
            return null;
        }

        if ($this->isTenantAdmin($user, $tenant)) {
            return LocationAccessLevel::MANAGER;
        }

        $value = $location->users()
            ->whereKey($user->getKey())
            ->first()
            ?->pivot
            ?->access_level;

        return is_string($value) ? LocationAccessLevel::tryFrom($value) : null;
    }

    /**
     * @return Builder<Location>
     */
    public function visibleLocations(User $user, Tenant $tenant): Builder
    {
        $query = $tenant->locations()->getQuery();

        if (! $user->canAccessTenant($tenant)) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->isTenantAdmin($user, $tenant)) {
            return $query;
        }

        return $query->whereHas('users', static fn (Builder $users): Builder => $users->whereKey($user->getKey()));
    }

    public function isTenantAdmin(User $user, Tenant $tenant): bool
    {
        return in_array(
            TenancyPermissionConstants::ROLE_ADMIN,
            $this->tenantPermissions->getTenantUserRoles($tenant, $user),
            true,
        );
    }
}
