<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReviewRequestRecipient;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewRequestRecipientPolicy
{
    public function __construct(private TenantPermissionService $tenantPermissionService) {}

    public function viewAny(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public function view(User $user, ReviewRequestRecipient $recipient): bool
    {
        return $this->hasRecordPermission($user, $recipient->tenant_id, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public function create(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS);
    }

    public function update(User $user, ReviewRequestRecipient $recipient): bool
    {
        return $this->hasRecordPermission($user, $recipient->tenant_id, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS);
    }

    public function delete(User $user, ReviewRequestRecipient $recipient): bool
    {
        return $this->update($user, $recipient);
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
