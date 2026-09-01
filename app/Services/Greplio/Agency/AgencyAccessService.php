<?php

namespace App\Services\Greplio\Agency;

use App\Constants\AgencyRole;
use App\Constants\AgencyTenantStatus;
use App\Models\AgencyAccount;
use App\Models\AgencyTenant;
use App\Models\AgencyUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Step 16A — agency authorization boundary.
 *
 * Agency users may access only explicitly managed tenants. Authorization is
 * always derived from the agency relationship + staff assignment, never from
 * URL parameters, email domains, or shared accounts.
 */
class AgencyAccessService
{
    /**
     * Resolve the agency the user belongs to, or null.
     */
    public function agencyForUser(User $user): ?AgencyAccount
    {
        $assignment = AgencyUserAssignment::query()
            ->where('user_id', $user->id)
            ->first();
        if ($assignment === null) {
            return null;
        }

        return AgencyAccount::query()->find($assignment->agency_id);
    }

    public function assignmentFor(User $user, AgencyAccount $agency): ?AgencyUserAssignment
    {
        return AgencyUserAssignment::query()
            ->where('agency_id', $agency->id)
            ->where('user_id', $user->id)
            ->first();
    }

    public function roleOf(User $user, AgencyAccount $agency): ?string
    {
        return $this->assignmentFor($user, $agency)?->role;
    }

    public function canAccessAgency(User $user, AgencyAccount $agency): bool
    {
        return $this->assignmentFor($user, $agency) !== null;
    }

    public function isOwner(User $user, AgencyAccount $agency): bool
    {
        return (int) $agency->owner_user_id === (int) $user->id
            || $this->roleOf($user, $agency) === AgencyRole::AGENCY_OWNER;
    }

    public function canManage(User $user, AgencyAccount $agency): bool
    {
        $role = $this->roleOf($user, $agency);

        return in_array($role, [AgencyRole::AGENCY_OWNER, AgencyRole::AGENCY_MANAGER], true);
    }

    public function canView(User $user, AgencyAccount $agency): bool
    {
        return $this->canAccessAgency($user, $agency);
    }

    /**
     * @return Collection<int, int> tenant ids the user may see for this agency
     */
    public function authorizedTenantIds(User $user, AgencyAccount $agency): Collection
    {
        $assignment = $this->assignmentFor($user, $agency);
        if ($assignment === null) {
            return collect();
        }

        $accepted = AgencyTenant::query()
            ->where('agency_id', $agency->id)
            ->where('status', AgencyTenantStatus::ACCEPTED)
            ->pluck('tenant_id');

        if ($assignment->all_clients || $this->isOwner($user, $agency)) {
            return $accepted->values();
        }

        return AgencyTenant::query()
            ->where('agency_id', $agency->id)
            ->where('status', AgencyTenantStatus::ACCEPTED)
            ->whereIn('tenant_id', function ($query) use ($user, $agency): void {
                $query->select('tenant_id')
                    ->from('agency_user_tenant_scopes')
                    ->where('agency_id', $agency->id)
                    ->where('user_id', $user->id);
            })
            ->pluck('tenant_id')
            ->values();
    }

    public function canManageClient(User $user, AgencyAccount $agency, Tenant $tenant): bool
    {
        if (! $this->canManage($user, $agency)) {
            return false;
        }

        return $this->authorizedTenantIds($user, $agency)->contains((int) $tenant->id);
    }

    public function relationshipFor(AgencyAccount $agency, Tenant $tenant): ?AgencyTenant
    {
        return AgencyTenant::query()
            ->where('agency_id', $agency->id)
            ->where('tenant_id', $tenant->id)
            ->first();
    }
}
