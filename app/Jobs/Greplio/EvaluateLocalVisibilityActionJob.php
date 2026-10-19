<?php

namespace App\Jobs\Greplio;

use App\Models\Location;
use App\Services\Greplio\LocalVisibility\LocalVisibilityCustomerDecisionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 31D — the production Local Visibility action pipeline for one location.
 *
 * Runs after measurements complete: rebuild eligible context → refresh
 * explanatory intelligence only when its fingerprint changed → Action Manager
 * (reuse when unchanged: 0 paid calls) → deterministic relevance gate + exact
 * target validation → persist the canonical customer decision → verification
 * lifecycle. Never runs on a page render, row click or drawer open.
 *
 * One attempt: a failing provider must not be retried into repeated paid calls;
 * the failure is recorded for operators and the page keeps rendering the last
 * trustworthy state.
 */
class EvaluateLocalVisibilityActionJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * Self-expire the unique lock: a killed worker must never block the
     * location's pipeline forever.
     */
    public int $uniqueFor = 3600;

    public function __construct(
        public int $tenantId,
        public int $locationId,
    ) {}

    public function uniqueId(): string
    {
        return 'local-visibility-action:'.$this->tenantId.':'.$this->locationId;
    }

    public function handle(LocalVisibilityCustomerDecisionService $decisions): void
    {
        $location = Location::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->locationId)
            ->first();

        if ($location === null) {
            return;
        }

        try {
            $summary = $decisions->refresh($location);

            Log::info('greplio.local_visibility.action_pipeline_completed', [
                'tenant_id' => $this->tenantId,
                'location_id' => $this->locationId,
                'ai_calls' => $summary['ai_calls'],
                'customer_status' => $summary['customer_status'],
                'authorized_action_type' => $summary['authorized_action_type'],
                'target' => $summary['target_type'].':'.$summary['target_id'],
            ]);
        } catch (Throwable $exception) {
            /* Provider failure never blanks the customer surface. */
            Log::warning('greplio.local_visibility.action_pipeline_failed', [
                'tenant_id' => $this->tenantId,
                'location_id' => $this->locationId,
                'failure' => $exception->getMessage(),
            ]);
        }
    }
}
