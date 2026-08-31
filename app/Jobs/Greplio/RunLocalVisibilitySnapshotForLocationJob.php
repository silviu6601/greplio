<?php

namespace App\Jobs\Greplio;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 4A.2 — one tenant+location dual-origin local visibility snapshot
 * run.
 *
 * The weekly dispatcher queues one job per eligible location. Each job
 * re-checks the automation gate and the tenant allowlist, then performs
 * bounded read-only provider scans for BOTH canonical origins: near-premises
 * (business coordinates) and market-reference (validated provider target
 * when one exists). Maximum 5 tracked terms x 2 origins = 10 provider
 * observations per location per week. One run covers both origins (unique
 * per tenant+location per day), so duplicate paid scans never happen. A
 * failing location never fails its tenant.
 */
class RunLocalVisibilitySnapshotForLocationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 604800;

    public function __construct(
        public int $tenantId,
        public int $locationId,
    ) {
        $this->onQueue('seo');
    }

    public function uniqueId(): string
    {
        return 'greplio:local-visibility:location:'.$this->tenantId.':'.$this->locationId.':'.now()->toDateString();
    }

    /**
     * Execute the job.
     */
    public function handle(
        LocalVisibilityScanService $scanService,
        LocalVisibilityMarketReferenceService $marketReferenceService,
    ): void {
        if (! (bool) config('services.greplio.local_visibility.enabled', false)) {
            Log::info('greplio.local_visibility.job_gate_disabled', [
                'tenant_id' => $this->tenantId,
                'location_id' => $this->locationId,
            ]);

            return;
        }

        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        if (! $this->tenantIsAllowed($tenant)) {
            return;
        }

        /** @var Location|null $location */
        $location = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('id', $this->locationId)
            ->first();

        if ($location === null || $location->status !== LocationStatus::ACTIVE) {
            return;
        }

        try {
            $nearResult = $scanService->scan($tenant, $location);
            $marketResult = $this->marketScan($scanService, $marketReferenceService, $tenant, $location);

            Log::info('greplio.local_visibility.location_job_completed', [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'status' => $nearResult['status'],
                'near_terms_checked' => $nearResult['terms_checked'],
                'near_provider_requests' => $nearResult['provider_requests'],
                'market_provider_requests' => $marketResult['provider_requests'] ?? 0,
                'provider_requests_total' => $nearResult['provider_requests'] + ($marketResult['provider_requests'] ?? 0),
                'target_found_count' => $nearResult['target_found_count'] + ($marketResult['target_found_count'] ?? 0),
                'target_not_found_count' => $nearResult['target_not_found_count'] + ($marketResult['target_not_found_count'] ?? 0),
                'failed' => $nearResult['failed'] + ($marketResult['failed'] ?? 0),
            ]);
        } catch (Throwable $exception) {
            // One location's failure never fails the tenant or the queue.
            Log::warning('greplio.local_visibility.location_job_failed', [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'exception_class' => $exception::class,
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('greplio.local_visibility.location_job_terminal_failure', [
            'tenant_id' => $this->tenantId,
            'location_id' => $this->locationId,
            'exception_class' => $exception === null ? null : $exception::class,
        ]);
    }

    private function tenantIsAllowed(Tenant $tenant): bool
    {
        $allowlist = array_values(array_filter(array_map(
            'trim',
            (array) config('services.greplio.local_visibility.tenant_allowlist', []),
        )));

        return $allowlist === [] || in_array((string) $tenant->uuid, $allowlist, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function marketScan(
        LocalVisibilityScanService $scanService,
        LocalVisibilityMarketReferenceService $marketReferenceService,
        Tenant $tenant,
        Location $location,
    ): ?array {
        $marketOrigin = $marketReferenceService->resolveFor($location);
        if ($marketOrigin === null) {
            return null;
        }

        return $scanService->scan($tenant, $location, origin: $marketOrigin);
    }
}
