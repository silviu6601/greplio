<?php

namespace App\Jobs\Greplio;

use App\Constants\LocationStatus;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerAnalysisService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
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
        LocalVisibilityManagerDecisionService $decisionService,
        LocalVisibilityManagerAnalysisService $analysisService,
        LocalVisibilityActionBridgeService $actionBridge,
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
            $this->runBackgroundChain($tenant, $location, $decisionService, $analysisService, $actionBridge);

            /*
             * Step 31D — the production action pipeline runs after the
             * measurements, as its own bounded job: eligible context →
             * intelligence refresh when the fingerprint changed → Action
             * Manager → relevance gate → persisted customer decision →
             * verification. Unchanged context costs 0 paid calls.
             */
            EvaluateLocalVisibilityActionJob::dispatch((int) $tenant->id, (int) $location->id);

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

    private function runBackgroundChain(
        Tenant $tenant,
        Location $location,
        LocalVisibilityManagerDecisionService $decisionService,
        LocalVisibilityManagerAnalysisService $analysisService,
        LocalVisibilityActionBridgeService $actionBridge,
    ): void {
        $decision = $decisionService->decisionFor($location);

        if ($decision['state'] === LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA
            || $decision['priority_query'] === null) {
            return;
        }

        // Step 4C — deterministic action bridge (cheap, no AI; may create a
        // grounded visibility candidate for the existing Content Manager).
        $bridge = $actionBridge->routeFor($location, $decision, allowWrites: true);
        Log::info('greplio.local_visibility.bridge_routed', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'action_state' => $bridge['action_state'],
            'action_owner' => $bridge['action_owner'],
            'target_resource_id' => $bridge['target_resource_id'],
            'visibility_fingerprint' => $bridge['visibility_fingerprint'],
        ]);

        // Step 4B.2 — background AI explanation ONLY when the decision
        // fingerprint differs from the accepted analysis, the subordinate
        // cost gate is enabled, and the failure cooldown allows a retry.
        if (! (bool) config('services.greplio.local_visibility.ai_manager_enabled', false)) {
            return;
        }

        $fingerprint = $analysisService->fingerprint($analysisService->evidencePacket($location, $decision));
        $accepted = $analysisService->latestAccepted((int) $tenant->id, (int) $location->id);

        if ($accepted !== null && $accepted['decision_fingerprint'] === $fingerprint) {
            return;
        }

        if (! $this->cooldownAllows($location, $fingerprint)) {
            Log::info('greplio.local_visibility.analysis_cooldown_skip', [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'visibility_fingerprint' => $fingerprint,
            ]);

            return;
        }

        $analysisService->prepare($tenant, $location);
    }

    private function cooldownAllows(Location $location, string $fingerprint): bool
    {
        $cooldownHours = max(1, (int) config('services.greplio.local_visibility.ai_failure_cooldown_hours', 24));
        $latestFailed = LocalVisibilityManagerAnalysis::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('decision_fingerprint', $fingerprint)
            ->where('status', LocalVisibilityManagerAnalysis::STATUS_FAILED)
            ->latest('generated_at')
            ->first();

        return $latestFailed === null
            || $latestFailed->generated_at === null
            || Carbon::parse($latestFailed->generated_at)->lt(now()->subHours($cooldownHours));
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
