<?php

namespace App\Services\Greplio;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Support\Str;
use InvalidArgumentException;

class DataForSeoLocationSyncDispatchService
{
    private const LATEST_REVIEW_DEPTH = 10;

    public function __construct(
        private DataForSeoDiagnosticsLogger $diagnosticsLogger,
    ) {}

    public function dispatchReviewSync(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        $identity = $this->googleIdentityForLocation($tenant, $location);

        DataForSeoReviewSyncJob::dispatch($location->id, $identity->id, [
            'depth' => self::LATEST_REVIEW_DEPTH,
            'trigger' => 'dashboard_action',
        ]);

        $this->logDispatched('reviews', $tenant, $location, $identity);

        return $identity;
    }

    public function dispatchBusinessProfileSync(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        $identity = $this->googleIdentityForLocation($tenant, $location);
        $syncRun = $this->createBusinessProfileSyncRun($location, $identity, 'dashboard_action');

        DataForSeoBusinessProfileSyncJob::dispatch($location->id, $identity->id, [], $syncRun->id);

        $this->logDispatched('business_profile', $tenant, $location, $identity);

        return $identity;
    }

    public function dispatchAllSyncs(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        $identity = $this->googleIdentityForLocation($tenant, $location);
        $syncRun = $this->createBusinessProfileSyncRun($location, $identity, 'dashboard_sync_all_action');

        DataForSeoReviewSyncJob::dispatch($location->id, $identity->id, [
            'depth' => self::LATEST_REVIEW_DEPTH,
            'trigger' => 'dashboard_sync_all_action',
        ]);
        DataForSeoBusinessProfileSyncJob::dispatch($location->id, $identity->id, [], $syncRun->id);

        $this->logDispatched('all', $tenant, $location, $identity);

        return $identity;
    }

    public function googleIdentityForLocation(Tenant $tenant, Location $location): ExternalLocationIdentity
    {
        if ((int) $location->tenant_id !== (int) $tenant->id) {
            $this->logRejected('tenant_mismatch', $tenant, $location);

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
            $this->logRejected('missing_identity', $tenant, $location);

            throw new InvalidArgumentException('Add a Google place ID or CID before running a DataForSEO sync for this location.');
        }

        if (data_get($identity->metadata, 'source') === 'greplio-demo-seeder') {
            $this->logRejected('demo_identity', $tenant, $location, $identity);

            throw new InvalidArgumentException('Demo Google identities cannot be used for live DataForSEO sync. Add the real Google Business Profile from Google first.');
        }

        if (! $this->hasRealLookingGoogleIdentifier($identity)) {
            $this->logRejected('missing_real_identifier', $tenant, $location, $identity);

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

    private function logDispatched(string $type, Tenant $tenant, Location $location, ExternalLocationIdentity $identity): void
    {
        $this->diagnosticsLogger->debug('dataforseo.sync.dispatch_queued', [
            'sync_type' => $type,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'identity_id' => $identity->id,
            'identifier_type' => $this->identifierType($identity),
            'has_cid' => filled($identity->cid),
            'has_place_id' => filled($identity->place_id),
            'review_depth' => in_array($type, ['reviews', 'all'], true) ? self::LATEST_REVIEW_DEPTH : null,
        ]);
    }

    private function logRejected(string $reason, Tenant $tenant, Location $location, ?ExternalLocationIdentity $identity = null): void
    {
        $this->diagnosticsLogger->warning('dataforseo.sync.dispatch_rejected', [
            'reason' => $reason,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'identity_id' => $identity?->id,
            'identifier_type' => $identity === null ? null : $this->identifierType($identity),
            'has_cid' => filled($identity?->cid),
            'has_place_id' => filled($identity?->place_id),
        ]);
    }

    private function identifierType(ExternalLocationIdentity $identity): ?string
    {
        if ($this->looksLikeGoogleCid($identity->cid)) {
            return 'cid';
        }

        if ($this->looksLikeGooglePlaceId($identity->place_id)) {
            return 'place_id';
        }

        return null;
    }

    private function createBusinessProfileSyncRun(Location $location, ExternalLocationIdentity $identity, string $trigger): BusinessProfileSyncRun
    {
        return BusinessProfileSyncRun::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now(),
            'metadata' => [
                'trigger' => $trigger,
            ],
        ]);
    }
}
