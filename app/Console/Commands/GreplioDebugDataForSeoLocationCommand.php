<?php

namespace App\Console\Commands;

use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\DataForSeoBusinessProfilePingbackUrlService;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\DataForSeoLocationParameterBuilder;
use App\Services\Greplio\DataForSeoReviewPingbackUrlService;
use App\Services\Greplio\GoogleMapsCidService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:debug-dataforseo-location {--location-id= : Location id to inspect} {--tenant-id= : Tenant id to scope the lookup}')]
#[Description('Print a safe DataForSEO diagnostic summary for a Greplio location.')]
class GreplioDebugDataForSeoLocationCommand extends Command
{
    public function handle(
        DataForSeoDiagnosticsLogger $diagnosticsLogger,
        DataForSeoReviewPingbackUrlService $reviewPingbackUrlService,
        DataForSeoBusinessProfilePingbackUrlService $businessProfilePingbackUrlService,
        GoogleMapsCidService $googleMapsCidService,
        DataForSeoLocationParameterBuilder $locationParameterBuilder,
    ): int {
        $locationId = $this->option('location-id');
        $tenantId = $this->option('tenant-id');

        if (blank($locationId) || blank($tenantId)) {
            $this->error('Provide --tenant-id and --location-id.');

            return self::FAILURE;
        }

        $location = Location::query()
            ->where('tenant_id', $tenantId)
            ->find($locationId);

        if ($location === null) {
            $this->error('Location was not found for the supplied tenant.');

            return self::FAILURE;
        }

        $identity = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $location->id)
            ->where('provider_slug', 'google')
            ->latest('id')
            ->first();

        $reviewPingbackUrl = $reviewPingbackUrlService->pingbackUrl();
        $businessProfilePingbackUrl = $businessProfilePingbackUrlService->pingbackUrl();
        $locationPayload = $locationParameterBuilder->payload($location);
        $locationMetadata = $locationParameterBuilder->metadata($locationPayload);

        $this->components->info('Location');
        $this->table(['Field', 'Value'], [
            ['tenant_id', $location->tenant_id],
            ['location_id', $location->id],
            ['name', $location->name],
            ['formatted_address', $location->formatted_address ?? trim(implode(', ', array_filter([$location->city, $location->state, $location->country])))],
            ['app_url', config('app.url')],
            ['dataforseo_pingback_base_url', config('services.dataforseo.pingback_base_url') ?: '[not configured]'],
            ['pingback_base_public', $this->pingbackBaseIsPublic() ? 'yes' : 'no'],
        ]);

        $this->components->info('Google Identity');
        $this->table(['Field', 'Value'], [
            ['identity_exists', $identity === null ? 'no' : 'yes'],
            ['identity_id', $identity?->id ?? '[none]'],
            ['cid', $identity?->cid ?? '[none]'],
            ['cid_present', filled($identity?->cid) ? 'yes' : 'no'],
            ['cid_numeric', $googleMapsCidService->numericCidOrNull($identity?->cid) !== null ? 'yes' : 'no'],
            ['place_id', $identity?->place_id ?? '[none]'],
            ['place_id_present', filled($identity?->place_id) ? 'yes' : 'no'],
            ['provider_location_id', $identity?->provider_location_id ?? '[none]'],
        ]);

        $this->components->info('Pingbacks');
        $this->table(['Field', 'Value'], [
            ['reviews_pingback_configured', $reviewPingbackUrl === null ? 'no' : 'yes'],
            ['business_profile_pingback_configured', $businessProfilePingbackUrl === null ? 'no' : 'yes'],
            ['reviews_pingback', json_encode($diagnosticsLogger->pingbackUrlSummary($reviewPingbackUrl))],
            ['business_profile_pingback', json_encode($diagnosticsLogger->pingbackUrlSummary($businessProfilePingbackUrl))],
        ]);

        $this->components->info('Generated Payload Summaries');
        $this->table(['Field', 'Value'], [
            ['reviews_identifier_type', $this->identifierType($identity, $googleMapsCidService, 'reviews')],
            ['business_profile_identifier_type', $this->identifierType($identity, $googleMapsCidService, 'business_profile')],
            ['has_cid', filled($identity?->cid) ? 'yes' : 'no'],
            ['has_place_id', filled($identity?->place_id) ? 'yes' : 'no'],
            ['location_parameter_type', $locationMetadata['location_parameter_type']],
            ['location_coordinate_present', $locationMetadata['location_coordinate_present'] ? 'yes' : 'no'],
            ['reviews_pingback_id_placeholder_present', $diagnosticsLogger->pingbackUrlSummary($reviewPingbackUrl)['id_placeholder_present'] ? 'yes' : 'no'],
            ['business_profile_pingback_id_placeholder_present', $diagnosticsLogger->pingbackUrlSummary($businessProfilePingbackUrl)['id_placeholder_present'] ? 'yes' : 'no'],
        ]);

        $this->components->info('Latest Review Sync Runs');
        $this->table(['id', 'status', 'raw_task_id', 'metadata_keys', 'started_at'], $this->latestReviewRuns($location));

        $this->components->info('Latest Business Profile Sync Runs');
        $this->table(['id', 'status', 'raw_task_id', 'metadata_keys', 'started_at'], $this->latestBusinessProfileRuns($location));

        $this->components->info('Counts');
        $this->table(['Metric', 'Count'], [
            ['reviews', Review::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count()],
            ['business_profile_snapshots', BusinessProfileSnapshot::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count()],
        ]);

        return self::SUCCESS;
    }

    private function pingbackBaseIsPublic(): bool
    {
        $baseUrl = (string) config('services.dataforseo.pingback_base_url');
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);

        return in_array($scheme, ['https', 'http'], true)
            && is_string($host)
            && ! Str::of($host)->lower()->is(['localhost', '127.0.0.1', '::1'])
            && ! Str::of($host)->lower()->endsWith('.local');
    }

    private function identifierType(?ExternalLocationIdentity $identity, GoogleMapsCidService $googleMapsCidService, string $type): string
    {
        if ($identity === null) {
            return 'missing_identity';
        }

        $cid = $googleMapsCidService->numericCidOrNull($identity->cid)
            ?? $googleMapsCidService->numericCidOrNull(data_get($identity->metadata, 'cid'));

        if ($cid !== null) {
            return $type === 'business_profile' ? 'keyword:cid' : 'cid';
        }

        if (filled($identity->place_id)) {
            return $type === 'business_profile' ? 'keyword:place_id' : 'place_id';
        }

        return 'keyword';
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function latestReviewRuns(Location $location): array
    {
        return ReviewSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (ReviewSyncRun $run): array => [
                $run->id,
                $run->status,
                $run->raw_task_id,
                implode(',', array_keys($run->metadata ?? [])),
                optional($run->started_at)->toDateTimeString(),
            ])
            ->all();
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function latestBusinessProfileRuns(Location $location): array
    {
        return BusinessProfileSyncRun::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (BusinessProfileSyncRun $run): array => [
                $run->id,
                $run->status,
                $run->raw_task_id,
                implode(',', array_keys($run->metadata ?? [])),
                optional($run->started_at)->toDateTimeString(),
            ])
            ->all();
    }
}
