<?php

namespace App\Services\Greplio;

use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Tenant;
use InvalidArgumentException;

class DataForSeoLocationSyncDispatchService
{
    public function dispatchReviewSync(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        $identity = $this->googleIdentityForLocation($tenant, $location);

        DataForSeoReviewSyncJob::dispatch($location->id, $identity->id);

        return $identity;
    }

    public function dispatchBusinessProfileSync(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        $identity = $this->googleIdentityForLocation($tenant, $location);

        DataForSeoBusinessProfileSyncJob::dispatch($location->id, $identity->id);

        return $identity;
    }

    public function dispatchAllSyncs(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        $identity = $this->googleIdentityForLocation($tenant, $location);

        DataForSeoReviewSyncJob::dispatch($location->id, $identity->id);
        DataForSeoBusinessProfileSyncJob::dispatch($location->id, $identity->id);

        return $identity;
    }

    public function googleIdentityForLocation(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        if ((int) $location->tenant_id !== (int) $tenant->id) {
            throw new InvalidArgumentException('This location does not belong to the current tenant.');
        }

        $identity = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->where(function ($query): void {
                $query
                    ->whereNotNull('cid')
                    ->orWhereNotNull('place_id');
            })
            ->orderByRaw('CASE WHEN cid IS NOT NULL THEN 0 WHEN place_id IS NOT NULL THEN 1 ELSE 2 END')
            ->first();

        if ($identity === null) {
            throw new InvalidArgumentException('Add a Google place ID or CID before running a DataForSEO sync for this location.');
        }

        return $identity;
    }
}
