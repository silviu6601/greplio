<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class LocationPolicy
{
    public function __construct(
        private TenantPermissionService $tenantPermissionService
    ) {}

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        );
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Location $location): bool
    {
        return $this->hasLocationPermission($user, $location, TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        );
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Location $location): bool
    {
        return $this->hasLocationPermission($user, $location, TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Location $location): bool
    {
        return $this->hasLocationPermission($user, $location, TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS);
    }

    public function deleteAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS,
        );
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Location $location): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Location $location): bool
    {
        return false;
    }

    private function hasLocationPermission(User $user, Location $location, string $permission): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $location->tenant,
            $user,
            $permission,
        ) && app(LocationAccessService::class)->canAccessLocation($user, $location->tenant, $location);
    }
}
