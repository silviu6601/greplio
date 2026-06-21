<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReputationTask;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReputationTaskPolicy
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

    public function view(User $user, ReputationTask $reputationTask): bool
    {
        return $this->hasTaskPermission($user, $reputationTask, TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS);
    }

    public function create(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public function update(User $user, ReputationTask $reputationTask): bool
    {
        return $this->hasTaskPermission($user, $reputationTask, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public function delete(User $user, ReputationTask $reputationTask): bool
    {
        return $this->hasTaskPermission($user, $reputationTask, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public function deleteAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            Filament::getTenant(),
            $user,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        );
    }

    public function restore(User $user, ReputationTask $reputationTask): bool
    {
        return false;
    }

    public function forceDelete(User $user, ReputationTask $reputationTask): bool
    {
        return false;
    }

    private function hasTaskPermission(User $user, ReputationTask $reputationTask, string $permission): bool
    {
        if ($reputationTask->location->tenant_id !== $reputationTask->tenant_id) {
            return false;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $reputationTask->tenant,
            $user,
            $permission,
        ) && app(LocationAccessService::class)->canAccessLocation($user, $reputationTask->tenant, $reputationTask->location_id);
    }
}
