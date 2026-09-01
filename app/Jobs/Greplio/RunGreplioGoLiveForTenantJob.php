<?php

namespace App\Jobs\Greplio;

use App\Constants\GreplioActivationProgressState;
use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Step 12A — dispatch canonical specialist-manager baseline work for one
 * tenant. No domain logic lives here; each capability runs through its
 * existing service with per-location failure isolation.
 */
class RunGreplioGoLiveForTenantJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $uniqueFor = 7200;

    public function __construct(
        public int $tenantId,
    ) {}

    public function handle(): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        // Idempotent: an already-completed activation reuses the baseline.
        if ($tenant->activation_completed_at !== null
            && in_array($tenant->go_live_state, [GreplioGoLiveState::LIVE, GreplioGoLiveState::LIVE_WITH_EXCEPTIONS], true)) {
            return;
        }

        $tenant->update([
            'go_live_state' => GreplioGoLiveState::ACTIVATING,
            'activation_progress' => $this->progress($tenant, 'running'),
        ]);

        $locations = Location::query()->where('tenant_id', $tenant->id)->where('status', 'active')->get();
        $progress = [];
        $failures = [];

        foreach ($locations as $location) {
            $progress[(string) $location->id] = $this->runForLocation($tenant, $location);
            if ($progress[(string) $location->id] === 'failed') {
                $failures[] = (int) $location->id;
            }
        }

        $tenant->update([
            'go_live_state' => $failures === [] ? GreplioGoLiveState::LIVE : GreplioGoLiveState::LIVE_WITH_EXCEPTIONS,
            'go_live_at' => $tenant->go_live_at ?? now(),
            'activation_completed_at' => now(),
            'activation_progress' => $progress,
        ]);

        app(GreplioTrustRecordService::class)->record(
            $tenant,
            'internal_analysis',
            $failures === [] ? GreplioTrustEventType::ACTIVATION_COMPLETED : GreplioTrustEventType::ACTIVATION_FAILED,
            null,
            'go_live',
            'tenant',
            (int) $tenant->id,
            null,
            null,
            GreplioTrustActorType::GREPLIO,
            null,
            $failures === []
                ? 'Portfolio activation completed.'
                : 'Portfolio activation completed with '.count($failures).' location exception(s).',
            null,
            null,
            null,
            ['failed_locations' => $failures],
        );
    }

    private function runForLocation(Tenant $tenant, Location $location): string
    {
        try {
            // Canonical baseline work — each call is idempotent and reuses
            // existing data (no duplicate reviews/issues/campaigns).
            app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
            $decision = app(ReviewGrowthManagerDecisionService::class)->decisionFor($location);
            app(ReviewGrowthCampaignPreparationService::class)->prepareFor($tenant, $location, $decision);

            return GreplioActivationProgressState::COMPLETED;
        } catch (\Throwable) {
            return 'failed';
        }
    }

    /**
     * @return array<string, string>
     */
    private function progress(Tenant $tenant, string $state): array
    {
        $progress = $tenant->activation_progress ?? [];
        foreach (Location::query()->where('tenant_id', $tenant->id)->pluck('id') as $locationId) {
            $progress[(string) $locationId] = $state;
        }

        return $progress;
    }

    public function uniqueId(): string
    {
        return 'greplio-go-live:'.$this->tenantId;
    }
}
