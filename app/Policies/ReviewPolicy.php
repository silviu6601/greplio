<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\Review;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewPolicy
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
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        );
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Review $review): bool
    {
        return $this->hasReviewPermission($user, $review, TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Review $review): bool
    {
        return $this->hasReviewPermission($user, $review, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Review $review): bool
    {
        return $this->hasReviewPermission($user, $review, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public function deleteAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Review $review): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Review $review): bool
    {
        return false;
    }

    private function hasReviewPermission(User $user, Review $review, string $permission): bool
    {
        if ($review->location->tenant_id !== $review->tenant_id) {
            return false;
        }

        if ($review->external_location_identity_id !== null && $review->externalLocationIdentity->tenant_id !== $review->tenant_id) {
            return false;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $review->tenant,
            $user,
            $permission,
        ) && app(LocationAccessService::class)->canAccessLocation($user, $review->tenant, $review->location_id);
    }
}
