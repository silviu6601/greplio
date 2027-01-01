<?php

namespace App\Console\Commands;

use App\Jobs\GenerateWeeklyPostDraft;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\ContentManager\WeeklyPostDraftService;
use Illuminate\Console\Command;

class DispatchWeeklyPostDrafts extends Command
{
    protected $signature = 'greplio:dispatch-weekly-post-drafts
        {--location= : Check one location}
        {--qa : Only isolated development QA locations}';

    protected $description = 'Queue one eligible private weekly post draft per connected business';

    public function handle(WeeklyPostDraftService $weekly): int
    {
        $query = Location::query();
        if ($this->option('qa')) {
            $query->whereIn('tenant_id', Tenant::query()->where('name', ProvisionWeeklyPostQa::TENANT)->select('id'));
        }
        if (($locationId = $this->option('location')) !== null) {
            $query->whereKey((int) $locationId);
        }

        $dispatched = 0;
        foreach ($query->get() as $location) {
            if (! $weekly->due($location, qa: (bool) $this->option('qa'))) {
                continue;
            }

            $period = $weekly->period($location);
            GenerateWeeklyPostDraft::dispatch(
                $location->getKey(),
                $period['period_key'],
                occurredAt: now()->toIso8601String(),
                qa: (bool) $this->option('qa'),
            );
            $dispatched++;
        }

        $this->info("Dispatched {$dispatched} weekly post draft job(s).");

        return self::SUCCESS;
    }
}
