<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\AggregateAgencyClientsJob;
use App\Models\AgencyAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;

/**
 * Step 16A — dispatch agency client aggregation (read model only).
 *
 * Registered behind the GREPLIO_AGENCY_ENABLED gate only for scheduling;
 * explicit invocation always works. Zero provider calls.
 */
class GreplioAgencyAggregateCommand extends Command
{
    protected $signature = 'greplio:agency:aggregate
        {--agency=* : Optional agency id(s); empty = all agencies}';

    protected $description = 'Dispatch agency client summary aggregation jobs (Step 16A)';

    public function handle(): int
    {
        if (! (bool) config('services.greplio.agency.enabled', false)) {
            $this->line('AGENCY_AGGREGATE: DISABLED (gate GREPLIO_AGENCY_ENABLED=false). 0 jobs.');

            return self::SUCCESS;
        }

        $agencyIds = $this->option('agency');
        $query = AgencyAccount::query();
        if ($agencyIds !== []) {
            $query->whereIn('id', array_map('intval', $agencyIds));
        }

        $dispatched = 0;
        foreach ($query->pluck('id') as $agencyId) {
            Queue::push(new AggregateAgencyClientsJob((int) $agencyId));
            $dispatched++;
        }

        $this->line(sprintf('AGENCY_AGGREGATE: DISPATCHED %d agency aggregation job(s).', $dispatched));

        return self::SUCCESS;
    }
}
