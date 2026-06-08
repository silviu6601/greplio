<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReviewRequestTemplate;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewRequestTemplatePolicy
{
    public function __construct(private TenantPermissionService $tenantPermissionService) {}

    public function viewAny(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public function view(User $user, ReviewRequestTemplate $template): bool
    {
        return $this->hasRecordPermission($user, $template->tenant_id, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public function create(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS);
    }

    public function update(User $user, ReviewRequestTemplate $template): bool
    {
        return $this->hasRecordPermission($user, $template->tenant_id, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS);
    }

    public function delete(User $user, ReviewRequestTemplate $template): bool
    {
        return $this->update($user, $template);
    }

    public function restore(User $user, ReviewRequestTemplate $template): bool
    {
        return false;
    }

    public function forceDelete(User $user, ReviewRequestTemplate $template): bool
    {
        return false;
    }

    private function hasCurrentTenantPermission(User $user, string $permission): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), $user, $permission);
    }

    private function hasRecordPermission(User $user, int $tenantId, string $permission): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && $tenant->id === $tenantId
            && $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, $permission);
    }
}
