<?php

namespace App\Jobs;

use App\Models\BusinessAction;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one customer-approved profile change to Google. It is never retried
 * automatically: a public write with an unknown outcome needs reconciliation.
 */
class ExecuteApprovedProfileChange implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 600;

    public function __construct(public int $actionId) {}

    public function uniqueId(): string
    {
        return (string) $this->actionId;
    }

    public function handle(ProfileChangeExecutionService $execution): void
    {
        $action = BusinessAction::query()->find($this->actionId);

        if ($action === null || $action->status !== 'approved') {
            return;
        }

        $execution->execute($action);
    }
}
