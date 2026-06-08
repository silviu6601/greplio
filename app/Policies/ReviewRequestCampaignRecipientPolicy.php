<?php

namespace App\Policies;

use App\Constants\TenancyPermissionConstants;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class ReviewRequestCampaignRecipientPolicy
{
    public function __construct(private TenantPermissionService $tenantPermissionService) {}

    public function viewAny(User $user): bool
    {
        return $this->tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), $user, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public function view(User $user, ReviewRequestCampaignRecipient $campaignRecipient): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null
            && $tenant->id === $campaignRecipient->tenant_id
            && $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }
}
