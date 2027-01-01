<?php

namespace App\Console\Commands;

use App\Jobs\GenerateWeeklyPostDraft;
use App\Models\Tenant;
use App\Services\ContentManager\WeeklyPostDraftService;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class QueueWeeklyPostQa extends Command
{
    protected $signature = 'greplio:queue-weekly-post-qa';

    protected $description = 'Queue two consecutive fictional QA weeks through the real job and worker path';

    public function handle(WeeklyPostDraftService $weekly, SimulatedExecutionGuard $guard): int
    {
        if (! $guard->isDevelopmentDeployment()) {
            $this->error('Refused outside a development deployment.');

            return self::FAILURE;
        }
        if (Cache::has('growth-06-1:qa-queued')) {
            return self::SUCCESS;
        }

        $tenant = Tenant::query()->where('name', 'GROWTH-06.1 Fictional Content QA')->firstOrFail();
        $at = [now()->copy()->subWeek(), now()->copy()];
        $queued = 0;
        foreach ($tenant->locations()->get() as $location) {
            foreach ($at as $moment) {
                $period = $weekly->period($location, $moment);
                GenerateWeeklyPostDraft::dispatch(
                    $location->getKey(),
                    $period['period_key'],
                    occurredAt: $moment->toIso8601String(),
                    qa: true,
                );
                $queued++;
            }
        }

        $this->info("Queued {$queued} fictional weekly post draft job(s).");
        Cache::forever('growth-06-1:qa-queued', true);

        return self::SUCCESS;
    }
}
