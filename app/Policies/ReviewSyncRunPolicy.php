<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReviewSyncRun;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewSyncRunPolicy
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
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, ReviewSyncRun $reviewSyncRun): bool
    {
        return $this->hasReviewSyncRunPermission($user, $reviewSyncRun);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, ReviewSyncRun $reviewSyncRun): bool
    {
        return $this->hasReviewSyncRunPermission($user, $reviewSyncRun);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, ReviewSyncRun $reviewSyncRun): bool
    {
        return $this->hasReviewSyncRunPermission($user, $reviewSyncRun);
    }

    public function deleteAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        );
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, ReviewSyncRun $reviewSyncRun): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, ReviewSyncRun $reviewSyncRun): bool
    {
        return false;
    }

    private function hasReviewSyncRunPermission(User $user, ReviewSyncRun $reviewSyncRun): bool
    {
        if ($reviewSyncRun->location->tenant_id !== $reviewSyncRun->tenant_id) {
            return false;
        }

        if ($reviewSyncRun->external_location_identity_id !== null && $reviewSyncRun->externalLocationIdentity->tenant_id !== $reviewSyncRun->tenant_id) {
            return false;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $reviewSyncRun->tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
        ) && app(LocationAccessService::class)->canAccessLocation($user, $reviewSyncRun->tenant, $reviewSyncRun->location_id);
    }
}
