<?php

namespace App\Console\Commands;

use App\Services\Greplio\GreplioDailyMonitoringService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

#[Signature('greplio:monitor-daily {--recent-minutes=1380 : Skip syncs started within this many minutes}')]
#[Description('Dispatch Greplio daily review and business profile monitoring jobs.')]
class GreplioDailyMonitoringCommand extends Command implements Isolatable
{
    /**
     * Execute the console command.
     */
    public function handle(GreplioDailyMonitoringService $dailyMonitoringService): int
    {
        $counts = $dailyMonitoringService->dispatchDailyMonitoring((int) $this->option('recent-minutes'));

        $this->info(sprintf(
            'Greplio daily monitoring queued %d review sync jobs and %d business profile sync jobs for %d eligible locations.',
            $counts['review_jobs_dispatched'],
            $counts['profile_jobs_dispatched'],
            $counts['eligible_locations'],
        ));

        if ($counts['review_jobs_skipped_recent'] > 0 || $counts['profile_jobs_skipped_recent'] > 0) {
            $this->line(sprintf(
                'Skipped %d review syncs and %d business profile syncs because a recent or running sync exists.',
                $counts['review_jobs_skipped_recent'],
                $counts['profile_jobs_skipped_recent'],
            ));
        }

        return self::SUCCESS;
    }
}
