<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReviewRequestCampaign;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewRequestCampaignPolicy
{
    public function __construct(private TenantPermissionService $tenantPermissionService) {}

    public function viewAny(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public function view(User $user, ReviewRequestCampaign $campaign): bool
    {
        return $this->hasRecordPermission($user, $campaign, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public function create(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS);
    }

    public function update(User $user, ReviewRequestCampaign $campaign): bool
    {
        return $this->hasRecordPermission($user, $campaign, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS);
    }

    public function delete(User $user, ReviewRequestCampaign $campaign): bool
    {
        return $this->update($user, $campaign);
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasCurrentTenantPermission($user, TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS);
    }

    public function send(User $user, ReviewRequestCampaign $campaign): bool
    {
        return $this->hasRecordPermission($user, $campaign, TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS);
    }

    public function restore(User $user, ReviewRequestCampaign $campaign): bool
    {
        return false;
    }

    public function forceDelete(User $user, ReviewRequestCampaign $campaign): bool
    {
        return false;
    }

    private function hasCurrentTenantPermission(User $user, string $permission): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), $user, $permission);
    }

    private function hasRecordPermission(User $user, ReviewRequestCampaign $campaign, string $permission): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && $tenant->id === $campaign->tenant_id
            && $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, $permission)
            && app(LocationAccessService::class)->canAccessLocation($user, $tenant, $campaign->location_id);
    }
}
