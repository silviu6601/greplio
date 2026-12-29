<?php

namespace App\Services;

use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The business the dashboard is working on. The address bar wins, then the last choice
 * remembered for this workspace, then the first business the user may open.
 */
class LocationContext
{
    public function __construct(private readonly LocationAccessService $access) {}

    /**
     * Read once per request: the sidebar, header and selector all ask for the same list.
     *
     * @return Collection<int, Location>
     */
    public function all(User $user, Tenant $tenant): Collection
    {
        $key = 'greplio.locations.'.$tenant->id.'.'.$user->id;
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, $this->access->visibleLocations($user, $tenant)->orderBy('name')->orderBy('id')->get()->toBase());
        }

        return request()->attributes->get($key);
    }

    public function current(User $user, Tenant $tenant): ?Location
    {
        $visible = $this->all($user, $tenant);

        foreach ([request()->route('location'), session($this->key($tenant))] as $id) {
            if (is_numeric($id) && ($match = $visible->firstWhere('id', (int) $id))) {
                return $match;
            }
        }

        return $visible->first();
    }

    public function remember(User $user, Tenant $tenant, int $locationId): void
    {
        if ($this->all($user, $tenant)->contains('id', $locationId)) {
            session([$this->key($tenant) => $locationId]);
        }
    }

    private function key(Tenant $tenant): string
    {
        return 'greplio.location.'.$tenant->id;
    }
}
