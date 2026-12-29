<?php

namespace App\Console\Commands;

use App\Models\BusinessTwinRun;
use App\Services\BusinessTwin\BusinessTwinSync;
use Illuminate\Console\Command;

class ReconcileBusinessTwin extends Command
{
    protected $signature = 'business-twin:reconcile';

    protected $description = 'Collect pending business twin tasks, and resume collections the spending pause stopped.';

    public function handle(BusinessTwinSync $sync): int
    {
        BusinessTwinRun::query()->whereIn('status', BusinessTwinRun::OPEN)
            ->where(fn ($query) => $query->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->oldest('id')->limit(100)->get()
            ->each(function (BusinessTwinRun $run) use ($sync): void {
                try {
                    $sync->reconcile($run);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });

        $sync->resumePaused();

        return self::SUCCESS;
    }
}
