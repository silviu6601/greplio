<?php

namespace App\Services\Greplio\GoLive;

use App\Constants\ReputationTaskStatus;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Operations\GreplioOperationsActionService;

/**
 * Step 12A — controlled operations-owner reconciliation.
 *
 * After owner setup, unassigned ACTIVE business-issue tasks recompute their
 * canonical owner and assign when one now exists. Existing assigned tasks
 * are preserved; no tasks are recreated; no arbitrary fallback.
 */
class GreplioOwnerReconciliationService
{
    public function __construct(
        private readonly GreplioOperationsActionService $operations,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function reconcile(Tenant $tenant, array $locationIds, ?User $actor = null): array
    {
        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
            ->whereNull('assigned_to_user_id')
            ->get();

        $assigned = 0;
        $stillUnassigned = 0;
        foreach ($tasks as $task) {
            $location = Location::query()->find($task->location_id);
            if ($location === null) {
                $stillUnassigned++;

                continue;
            }

            $owner = $this->operations->assign($tenant, $task, $actor);
            if ($owner !== null && $task->refresh()->assigned_to_user_id !== null) {
                $assigned++;
            } else {
                $stillUnassigned++;
            }
        }

        return [
            'considered' => $tasks->count(),
            'assigned' => $assigned,
            'still_unassigned' => $stillUnassigned,
        ];
    }
}
