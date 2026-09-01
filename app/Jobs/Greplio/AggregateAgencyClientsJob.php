<?php

namespace App\Jobs\Greplio;

use App\Models\AgencyAccount;
use App\Models\User;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\GreplioAgencyCommandCenterService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Step 16A — cheap persisted agency client aggregation.
 *
 * No provider calls, no AI, no per-client manager execution on render.
 * One tenant's failure never fails the agency aggregation.
 */
class AggregateAgencyClientsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly int $agencyId,
    ) {}

    public function uniqueId(): string
    {
        return 'agency-aggregate:'.$this->agencyId;
    }

    public function handle(
        GreplioAgencyCommandCenterService $commandCenter,
        AgencyAccessService $access,
    ): void {
        $agency = AgencyAccount::query()->find($this->agencyId);
        $owner = $agency !== null ? User::query()->find($agency->owner_user_id) : null;
        if ($agency === null || $owner === null) {
            Log::warning('greplio.agency.aggregate.skipped', ['agency_id' => $this->agencyId, 'reason' => 'missing_agency_or_owner']);

            return;
        }

        if (! $access->canAccessAgency($owner, $agency)) {
            Log::warning('greplio.agency.aggregate.skipped', ['agency_id' => $this->agencyId, 'reason' => 'owner_not_assigned']);

            return;
        }

        $result = $commandCenter->refresh($agency, $owner);
        Log::info('greplio.agency.aggregate.completed', [
            'agency_id' => $this->agencyId,
            'processed' => $result['processed'],
            'failed' => $result['failed'],
        ]);
    }
}
