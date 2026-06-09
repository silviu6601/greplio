<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ExternalLocationIdentity;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ExternalLocationIdentityPolicy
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
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        );
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, ExternalLocationIdentity $externalLocationIdentity): bool
    {
        return $this->hasIdentityPermission($user, $externalLocationIdentity);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        );
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, ExternalLocationIdentity $externalLocationIdentity): bool
    {
        return $this->hasIdentityPermission($user, $externalLocationIdentity);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ExternalLocationIdentity $externalLocationIdentity): bool
    {
        return $this->hasIdentityPermission($user, $externalLocationIdentity);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, ExternalLocationIdentity $externalLocationIdentity): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, ExternalLocationIdentity $externalLocationIdentity): bool
    {
        return false;
    }

    private function hasIdentityPermission(User $user, ExternalLocationIdentity $externalLocationIdentity): bool
    {
        if ($externalLocationIdentity->location->tenant_id !== $externalLocationIdentity->tenant_id) {
            return false;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $externalLocationIdentity->tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
        ) && app(LocationAccessService::class)->canAccessLocation($user, $externalLocationIdentity->tenant, $externalLocationIdentity->location_id);
    }
}
