<?php

namespace App\Services\Greplio;

use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Support\Str;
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

        if (data_get($identity->metadata, 'source') === 'greplio-demo-seeder') {
            throw new InvalidArgumentException('Demo Google identities cannot be used for live DataForSEO sync. Add the real Google Business Profile from Google first.');
        }

        if (! $this->hasRealLookingGoogleIdentifier($identity)) {
            throw new InvalidArgumentException('Add a real Google place ID or CID before running a live DataForSEO sync for this location.');
        }

        return $identity;
    }

    private function hasRealLookingGoogleIdentifier(ExternalLocationIdentity $identity): bool
    {
        return $this->looksLikeGoogleCid($identity->cid)
            || $this->looksLikeGooglePlaceId($identity->place_id);
    }

    private function looksLikeGoogleCid(?string $cid): bool
    {
        if (blank($cid)) {
            return false;
        }

        return preg_match('/^[1-9][0-9]{9,24}$/', (string) $cid) === 1;
    }

    private function looksLikeGooglePlaceId(?string $placeId): bool
    {
        if (blank($placeId)) {
            return false;
        }

        $placeId = (string) $placeId;

        if (strlen($placeId) < 16 || str_contains($placeId, ' ')) {
            return false;
        }

        if (Str::of($placeId)->lower()->contains(['demo', 'fake', 'test', 'example', 'greplio'])) {
            return false;
        }

        return Str::startsWith($placeId, 'ChIJ');
    }
}
