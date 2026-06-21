<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReviewRequestAsset;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewRequestAssetPolicy
{
    public function __construct(
        private TenantPermissionService $tenantPermissionService
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    public function view(User $user, ReviewRequestAsset $reviewRequestAsset): bool
    {
        return $this->hasAssetPermission($user, $reviewRequestAsset, TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS);
    }

    public function create(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public function update(User $user, ReviewRequestAsset $reviewRequestAsset): bool
    {
        return $this->hasAssetPermission($user, $reviewRequestAsset, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public function delete(User $user, ReviewRequestAsset $reviewRequestAsset): bool
    {
        return $this->hasAssetPermission($user, $reviewRequestAsset, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public function deleteAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public function restore(User $user, ReviewRequestAsset $reviewRequestAsset): bool
    {
        return false;
    }

    public function forceDelete(User $user, ReviewRequestAsset $reviewRequestAsset): bool
    {
        return false;
    }

    private function hasAssetPermission(User $user, ReviewRequestAsset $reviewRequestAsset, string $permission): bool
    {
        if ($reviewRequestAsset->location->tenant_id !== $reviewRequestAsset->tenant_id) {
            return false;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $reviewRequestAsset->tenant,
            $user,
            $permission,
        ) && app(LocationAccessService::class)->canAccessLocation($user, $reviewRequestAsset->tenant, $reviewRequestAsset->location_id);
    }
}
