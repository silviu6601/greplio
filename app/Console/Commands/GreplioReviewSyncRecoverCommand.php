<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\ReviewSyncRun;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Step 44A — stale review-sync recovery.
 *
 * A review sync job that is killed mid-flight (worker timeout, deploy, OOM)
 * leaves its ReviewSyncRun row in `running` forever. Because the canonical sync
 * path treats an existing running row as "sync in progress", that location then
 * stops being monitored permanently — the defect that stopped Berăria Veche's
 * imports after 2026-09-21.
 *
 * This command closes only the stale run rows (no review data is touched) and
 * re-dispatches the canonical DataForSEO review sync for those locations.
 */
class GreplioReviewSyncRecoverCommand extends Command
{
    protected $signature = 'greplio:review-sync-recover
        {--stale-minutes=120 : A running row older than this is considered stale}
        {--tenant= : Restrict to one tenant id}
        {--location= : Restrict to one location id}
        {--dry-run : Report the stale runs without changing anything}';

    protected $description = 'Recover stale review-sync runs and re-dispatch the canonical review sync';

    public function handle(): int
    {
        $threshold = Carbon::now()->subMinutes(max(15, (int) $this->option('stale-minutes')));
        $dryRun = (bool) $this->option('dry-run');

        $runs = ReviewSyncRun::query()
            ->where('status', 'running')
            ->where('started_at', '<=', $threshold)
            ->when(filled($this->option('tenant')), fn ($query) => $query->where('tenant_id', (int) $this->option('tenant')))
            ->when(filled($this->option('location')), fn ($query) => $query->where('location_id', (int) $this->option('location')))
            ->get();

        if ($runs->isEmpty()) {
            $this->line('REVIEW_SYNC_RECOVERY stale_runs=0');

            return self::SUCCESS;
        }

        $this->line(sprintf('REVIEW_SYNC_RECOVERY stale_runs=%d dry_run=%s', $runs->count(), $dryRun ? 'yes' : 'no'));

        $dispatched = 0;
        foreach ($runs as $run) {
            $this->line(sprintf(
                '  run=%d tenant=%d location=%d started=%s',
                $run->id,
                $run->tenant_id,
                $run->location_id,
                (string) $run->started_at,
            ));

            if ($dryRun) {
                continue;
            }

            $run->forceFill([
                'status' => 'failed',
                'finished_at' => Carbon::now(),
                'error_message' => 'stale_run_recovered: no completion or provider task progress',
            ])->save();

            $identity = ExternalLocationIdentity::query()
                ->where('location_id', $run->location_id)
                ->where('provider_slug', 'google')
                ->first();

            if ($identity === null) {
                $this->warn('    no google identity for location '.$run->location_id.' — monitoring cannot be re-dispatched');

                continue;
            }

            DataForSeoReviewSyncJob::dispatch((int) $run->location_id, (int) $identity->id, [
                'depth' => (int) ($run->requested_depth ?: 10),
                'trigger' => 'stale_run_recovery',
            ]);
            $dispatched++;
        }

        $this->line(sprintf('REVIEW_SYNC_RECOVERY recovered=%d re_dispatched=%d', $dryRun ? 0 : $runs->count(), $dispatched));

        return self::SUCCESS;
    }
}
