<?php

namespace App\Services\Greplio\GoLive;

use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Jobs\Greplio\RunGreplioGoLiveForTenantJob;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;

/**
 * Step 12A — controlled portfolio activation.
 *
 * Idempotent: existing baseline data is reused, never regenerated
 * unnecessarily. Dispatches a queued job that fans out canonical specialist
 * manager work; the job contains no domain logic. One location failure never
 * blocks the portfolio.
 */
class GreplioActivationService
{
    public function __construct(
        private readonly GreplioTrustRecordService $trust,
    ) {}

    /**
     * @return array{queued: bool, state: string, message: string}
     */
    public function activate(Tenant $tenant, ?User $actor = null): array
    {
        if (in_array($tenant->go_live_state, [GreplioGoLiveState::ACTIVATION_QUEUED, GreplioGoLiveState::ACTIVATING, GreplioGoLiveState::LIVE, GreplioGoLiveState::LIVE_WITH_EXCEPTIONS], true)) {
            return ['queued' => false, 'state' => (string) $tenant->go_live_state, 'message' => 'Greplio is already live or activation is already running; baseline work is reused.'];
        }

        $tenant->update([
            'go_live_state' => GreplioGoLiveState::ACTIVATION_QUEUED,
            'activation_started_at' => now(),
            'activation_progress' => $this->progressFor($tenant, 'queued'),
        ]);

        $this->trust->record(
            $tenant,
            'internal_analysis',
            GreplioTrustEventType::ACTIVATION_STARTED,
            null,
            'go_live',
            'tenant',
            (int) $tenant->id,
            null,
            $actor,
            $actor !== null ? GreplioTrustActorType::USER : GreplioTrustActorType::GREPLIO,
            null,
            'Portfolio activation queued.',
        );

        RunGreplioGoLiveForTenantJob::dispatch((int) $tenant->id);

        return ['queued' => true, 'state' => GreplioGoLiveState::ACTIVATION_QUEUED, 'message' => 'Activation queued.'];
    }

    /**
     * @return array<string, string>
     */
    private function progressFor(Tenant $tenant, string $state): array
    {
        $locations = Location::query()->where('tenant_id', $tenant->id)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        $progress = [];
        foreach ($locations as $locationId) {
            $progress[$locationId] = $state;
        }

        return $progress;
    }
}
