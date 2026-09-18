<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Models\GoogleProfileHealthIssue;
use App\Models\User;

/**
 * Step 28B.1 — the human side of a Profile Health issue.
 *
 * Resolve claims the work is done (verified later from the profile facts);
 * dismiss sets the recommendation aside with a short reason; reopen puts it
 * back into the queue. None of this touches Google.
 */
class GoogleProfileHealthIssueWorkflowService
{
    public function resolve(GoogleProfileHealthIssue $issue, User $user): GoogleProfileHealthIssue
    {
        $issue->update([
            'status' => GoogleProfileHealthIssueStatus::RESOLVED,
            'resolution_source' => GoogleProfileHealthIssueStatus::RESOLUTION_USER,
            'resolved_at' => now(),
            'resolved_by' => $user->id,
            'verified_fixed_at' => null,
            'dismissed_at' => null,
            'dismissed_by' => null,
            'dismissal_reason' => null,
            'dismissal_note' => null,
        ]);

        return $issue->refresh();
    }

    public function dismiss(GoogleProfileHealthIssue $issue, User $user, ?string $reason = null, ?string $note = null): GoogleProfileHealthIssue
    {
        $issue->update([
            'status' => GoogleProfileHealthIssueStatus::DISMISSED,
            'dismissed_at' => now(),
            'dismissed_by' => $user->id,
            'dismissal_reason' => $reason,
            'dismissal_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 300) : null,
            'resolution_source' => null,
            'resolved_at' => null,
            'resolved_by' => null,
            'verified_fixed_at' => null,
        ]);

        return $issue->refresh();
    }

    public function reopen(GoogleProfileHealthIssue $issue, User $user): GoogleProfileHealthIssue
    {
        $provenance = (array) ($issue->plan_provenance ?? []);
        $provenance['reopened_at'] = now()->toIso8601String();
        $provenance['reopened_reason'] = 'reopened_by_user';
        $provenance['reopened_by'] = $user->id;

        $issue->update([
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'resolution_source' => null,
            'resolved_at' => null,
            'resolved_by' => null,
            'verified_fixed_at' => null,
            'dismissed_at' => null,
            'dismissed_by' => null,
            'dismissal_reason' => null,
            'dismissal_note' => null,
            'plan_provenance' => $provenance,
        ]);

        return $issue->refresh();
    }
}
