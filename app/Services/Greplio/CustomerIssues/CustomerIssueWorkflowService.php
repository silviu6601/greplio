<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueStatus;
use App\Models\CustomerIssue;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Step 26B — the human-controlled Customer Issues workflow.
 *
 * Nothing here touches the review, Google, or the analysis: resolving an issue
 * is a Greplio-internal decision the manager owns.
 */
class CustomerIssueWorkflowService
{
    public function resolve(CustomerIssue $issue, ?User $user = null): CustomerIssue
    {
        return $this->apply($issue, CustomerIssueStatus::RESOLVED, $user);
    }

    public function dismiss(CustomerIssue $issue, ?User $user = null): CustomerIssue
    {
        return $this->apply($issue, CustomerIssueStatus::DISMISSED, $user);
    }

    public function watch(CustomerIssue $issue, ?User $user = null): CustomerIssue
    {
        return $this->apply($issue, CustomerIssueStatus::WATCHING, $user);
    }

    /**
     * Reopen a closed issue back into the queue it belongs to right now.
     */
    public function reopen(CustomerIssue $issue, ?User $user = null): CustomerIssue
    {
        $priority = $issue->analysis?->priority;

        return $this->apply(
            $issue,
            CustomerIssueStatus::defaultForPriority((string) $priority),
            $user,
        );
    }

    public function apply(CustomerIssue $issue, string $status, ?User $user = null): CustomerIssue
    {
        if (! in_array($status, CustomerIssueStatus::all(), true)) {
            return $issue;
        }

        $now = Carbon::now();

        $issue->status = $status;
        $issue->resolved_at = $status === CustomerIssueStatus::RESOLVED ? $now : null;
        $issue->dismissed_at = $status === CustomerIssueStatus::DISMISSED ? $now : null;
        $issue->updated_by_user_id = $user?->id;
        $issue->save();

        return $issue;
    }
}
