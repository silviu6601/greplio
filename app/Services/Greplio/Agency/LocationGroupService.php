<?php

namespace App\Services\Greplio\Agency;

use App\Constants\LocationGroupType;
use App\Models\Location;
use App\Models\LocationGroup;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Step 16A — bounded single-layer location grouping (region/district/brand/
 * division). One simple grouping layer; no nested organization trees.
 */
class LocationGroupService
{
    public function createGroup(Tenant $tenant, string $name, string $type, ?User $actor = null): LocationGroup
    {
        if (! in_array($type, LocationGroupType::ALL, true)) {
            throw new InvalidArgumentException(__('Invalid location group type.'));
        }

        $exists = LocationGroup::query()
            ->where('tenant_id', $tenant->id)
            ->where('type', $type)
            ->where('name', $name)
            ->exists();
        if ($exists) {
            throw new InvalidArgumentException(__('A location group with this name and type already exists.'));
        }

        return LocationGroup::query()->create([
            'uuid' => Str::uuid()->toString(),
            'tenant_id' => $tenant->id,
            'name' => $name,
            'type' => $type,
            'created_by_user_id' => $actor?->id,
        ]);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    public function setLocations(LocationGroup $group, Tenant $tenant, array $locationIds, ?User $actor = null): LocationGroup
    {
        $this->assertTenantScope($group, $tenant);

        $validIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->pluck('id')
            ->all();

        $group->locations()->syncWithPivotValues($validIds, ['tenant_id' => $tenant->id]);

        return $group->load('locations');
    }

    public function assignUser(LocationGroup $group, Tenant $tenant, User $user, ?User $actor = null): void
    {
        $this->assertTenantScope($group, $tenant);

        if (! $tenant->users()->where('users.id', $user->id)->exists()) {
            throw new InvalidArgumentException(__('The user is not a member of this tenant.'));
        }

        $group->assignedUsers()->syncWithoutDetaching([
            $user->id => ['tenant_id' => $tenant->id, 'assignment_role' => 'regional_manager'],
        ]);
    }

    public function removeUser(LocationGroup $group, User $user): void
    {
        $group->assignedUsers()->detach($user->id);
    }

    /**
     * @return Collection<int, int>
     */
    public function locationIdsForUser(Tenant $tenant, User $user): Collection
    {
        return LocationGroup::query()
            ->where('tenant_id', $tenant->id)
            ->whereHas('assignedUsers', fn ($query) => $query->where('users.id', $user->id))
            ->get()
            ->flatMap(fn (LocationGroup $group): Collection => $group->locations()->pluck('location_id'))
            ->unique()
            ->values();
    }

    private function assertTenantScope(LocationGroup $group, Tenant $tenant): void
    {
        if ((int) $group->tenant_id !== (int) $tenant->id) {
            throw new InvalidArgumentException(__('The location group does not belong to this tenant.'));
        }
    }
}
