<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReviewRequestSendingSetting;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewRequestSendingSettingPolicy
{
    public function __construct(private TenantPermissionService $tenantPermissionService) {}

    public function viewAny(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS);
    }

    public function view(User $user, ReviewRequestSendingSetting $setting): bool
    {
        return $this->hasRecordPermission($user, $setting->tenant_id);
    }

    public function create(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS);
    }

    public function update(User $user, ReviewRequestSendingSetting $setting): bool
    {
        return $this->hasRecordPermission($user, $setting->tenant_id);
    }

    private function hasCurrentTenantPermission(User $user, string $permission): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), $user, $permission);
    }

    private function hasRecordPermission(User $user, int $tenantId): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && $tenant->id === $tenantId
            && $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS);
    }
}
