<?php

namespace App\Services\Greplio\Access;

use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Agency\LocationGroupService;
use App\Services\TenantPermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class LocationAccessService
{
    public function __construct(
        private TenantPermissionService $tenantPermissionService,
    ) {}

    public function canViewAllLocations(User $user, Tenant $tenant): bool
    {
        if (! $this->userBelongsToTenant($user, $tenant)) {
            return false;
        }

        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->tenantPermissionService->getTenantUserRoles($tenant, $user), true)) {
            return true;
        }

        return $this->tenantPermissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        );
    }

    public function assignedLocationIds(User $user, Tenant $tenant): Collection
    {
        if (! $this->userBelongsToTenant($user, $tenant)) {
            return collect();
        }

        $directLocationIds = LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->pluck('location_id');

        $groupLocationIds = app(LocationGroupService::class)->locationIdsForUser($tenant, $user);

        if (! config('app.teams_enabled', false)) {
            return $directLocationIds
                ->merge($groupLocationIds)
                ->unique()
                ->values();
        }

        $tenantUser = $user->tenants()
            ->where('tenant_id', $tenant->id)
            ->first()
            ?->pivot;

        $teamIds = $tenantUser?->teams()
            ->where('tenant_id', $tenant->id)
            ->pluck('teams.id') ?? collect();

        if ($teamIds->isEmpty()) {
            return $directLocationIds
                ->merge($groupLocationIds)
                ->unique()
                ->values();
        }

        $teamLocationIds = LocationTeamAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('team_id', $teamIds)
            ->pluck('location_id');

        return $directLocationIds
            ->merge($teamLocationIds)
            ->merge($groupLocationIds)
            ->unique()
            ->values();
    }

    public function accessibleLocationIds(User $user, Tenant $tenant): Collection
    {
        if (! $this->userBelongsToTenant($user, $tenant)) {
            return collect();
        }

        if ($this->canViewAllLocations($user, $tenant)) {
            return Location::query()
                ->where('tenant_id', $tenant->id)
                ->pluck('id');
        }

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $this->assignedLocationIds($user, $tenant))
            ->pluck('id');
    }

    public function canAccessLocation(User $user, Tenant $tenant, Location|int $location): bool
    {
        $locationId = $location instanceof Location ? $location->id : $location;

        return $this->accessibleLocationIds($user, $tenant)->contains($locationId);
    }

    public function scopeQueryToAccessibleLocations(Builder $query, User $user, Tenant $tenant, string $locationColumn = 'location_id'): Builder
    {
        $locationIds = $this->accessibleLocationIds($user, $tenant);

        if ($locationIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($locationColumn, $locationIds);
    }

    private function userBelongsToTenant(User $user, Tenant $tenant): bool
    {
        return $user->tenants()
            ->where('tenant_id', $tenant->id)
            ->exists();
    }
}
