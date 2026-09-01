<?php

namespace App\Services\Greplio\Operations;

use App\Constants\GreplioOperationsActionType;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\TenancyPermissionConstants;
use App\Models\BusinessIssue;
use App\Models\GreplioAutonomyPolicy;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Carbon;

/**
 * Step 11A — reputation-driven operations loop.
 *
 * BusinessIssueManagerService remains the issue authority. This service
 * converts durable issues into deterministic operational actions with
 * concrete completion criteria, assigns owners, sets severity-based due
 * dates, records completion, and feeds the Trust Record. It never marks an
 * issue resolved and never claims completion == resolution.
 */
class GreplioOperationsActionService
{
    public const PREPARED_BY = 'greplio_operations_manager';

    /**
     * Deterministic issue type → action mapping with completion criteria.
     *
     * @return array<string, mixed>|null
     */
    public function templateFor(string $issueType): ?array
    {
        return match ($issueType) {
            'wait_time' => [
                'action_type' => GreplioOperationsActionType::WAIT_TIME_INVESTIGATION,
                'instructions' => 'Investigate peak waiting periods at this location and identify ONE concrete operational change (staffing, queue, or process). Document what you found and the change you will make.',
                'completion_criterion' => 'One operational change identified and documented.',
            ],
            'cleanliness' => [
                'action_type' => GreplioOperationsActionType::CLEANLINESS_INSPECTION,
                'instructions' => 'Complete a location cleanliness inspection covering public areas, restrooms, and service areas. Document findings and corrective steps.',
                'completion_criterion' => 'Inspection completed with findings and corrective steps recorded.',
            ],
            'staff_behavior',
            'staff_communication' => [
                'action_type' => GreplioOperationsActionType::STAFF_COACHING_PROCESS_CHECK,
                'instructions' => 'Manager review with staff covering communication and service expectations, plus a repeatable process check. Document coaching completed and any follow-up.',
                'completion_criterion' => 'Coaching session and process check completed and documented.',
            ],
            'appointment_delay',
            'scheduling' => [
                'action_type' => GreplioOperationsActionType::SCHEDULING_REVIEW,
                'instructions' => 'Review appointment scheduling delays and booking capacity. Identify ONE schedule change and document it.',
                'completion_criterion' => 'One scheduling change identified and documented.',
            ],
            'pricing' => [
                'action_type' => GreplioOperationsActionType::PRICING_COMMUNICATION_REVIEW,
                'instructions' => 'Verify pricing clarity and how prices are communicated to customers. Document any clarification needed.',
                'completion_criterion' => 'Pricing/communication review completed and documented.',
            ],
            'food_quality',
            'service_quality' => [
                'action_type' => GreplioOperationsActionType::QUALITY_MANAGER_REVIEW,
                'instructions' => 'Manager operational quality review of the product or service delivery. Document findings and one improvement.',
                'completion_criterion' => 'Quality review completed with one improvement documented.',
            ],
            default => [
                'action_type' => GreplioOperationsActionType::GENERAL_OPERATIONAL_REVIEW,
                'instructions' => 'Investigate the recurring customer feedback theme at this location and document the operational cause plus one concrete change.',
                'completion_criterion' => 'Operational cause documented with one concrete change.',
            ],
        };
    }

    /**
     * Prepare a deterministic action for a durable business issue. Repeated
     * refresh never creates a duplicate active task for the same issue.
     */
    public function prepareForIssue(
        BusinessIssue $issue,
        ?User $actor = null,
        ?string $correlationId = null,
        ?GreplioAutonomyPolicy $policy = null,
        ?Carbon $now = null,
    ): ?ReputationTask {
        if ($issue->action_resource_id !== null) {
            $existing = ReputationTask::query()->find((int) $issue->action_resource_id);

            if ($existing !== null && ! in_array($existing->status, [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED], true)) {
                return null;
            }
        }

        $duplicate = ReputationTask::query()
            ->where('tenant_id', $issue->tenant_id)
            ->where('business_issue_id', $issue->id)
            ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
            ->exists();

        if ($duplicate) {
            return null;
        }

        // A previously completed action suppresses follow-up until the
        // durable issue is reopened by fresh recurrence evidence.
        $completedPrior = ReputationTask::query()
            ->where('tenant_id', $issue->tenant_id)
            ->where('business_issue_id', $issue->id)
            ->where('status', ReputationTaskStatus::COMPLETED)
            ->exists();
        if ($completedPrior && $issue->status !== BusinessIssue::STATUS_OPEN) {
            return null;
        }

        $template = $this->templateFor((string) $issue->issue_type);
        $dueAt = $this->dueDateFor($issue, $now);
        $priorTaskCount = ReputationTask::query()
            ->where('tenant_id', $issue->tenant_id)
            ->where('business_issue_id', $issue->id)
            ->count();
        $sourceKey = 'issue:'.$issue->id.($priorTaskCount > 0 ? ':'.($priorTaskCount + 1) : '');
        $task = ReputationTask::create([
            'tenant_id' => $issue->tenant_id,
            'location_id' => $issue->location_id,
            'business_issue_id' => $issue->id,
            'task_type' => ReputationTaskType::INVESTIGATE_RECURRING_ISSUE,
            'action_type' => $template['action_type'],
            'status' => ReputationTaskStatus::OPEN,
            'title' => __(':criterion', ['criterion' => $template['completion_criterion']]),
            'description' => $template['instructions'],
            'due_at' => $dueAt,
            'source' => 'business_issue',
            'source_key' => $sourceKey,
            'prepared_by' => self::PREPARED_BY,
            'source_manager' => 'business_issues',
            'autonomy_correlation_id' => $correlationId,
            'metadata' => [
                'issue_id' => (int) $issue->id,
                'issue_type' => (string) $issue->issue_type,
                'manager_reason' => 'Recurring negative review theme requiring an operational response.',
                'completion_criterion' => $template['completion_criterion'],
                'evidence' => [
                    'current_period_count' => $issue->current_period_count,
                    'previous_period_count' => $issue->previous_period_count,
                ],
            ],
        ]);

        $issue->update([
            'action_status' => BusinessIssue::ACTION_NOT_STARTED,
            'action_resource_type' => 'reputation_task',
            'action_resource_id' => (int) $task->id,
            'action_prepared_at' => $now ?? now(),
            'status' => BusinessIssue::STATUS_ACTION_PREPARED,
        ]);

        app(GreplioTrustRecordService::class)->record(
            $issue->tenant,
            'internal_operational_task_creation',
            GreplioTrustEventType::PREPARED,
            $issue->location_id,
            'business_issues',
            'reputation_task',
            (int) $task->id,
            $correlationId,
            $actor,
            $actor !== null ? GreplioTrustActorType::USER : GreplioTrustActorType::GREPLIO,
            $policy,
            'Operational action prepared for recurring issue.',
            null,
            null,
            null,
            ['issue_id' => (int) $issue->id, 'issue_type' => (string) $issue->issue_type],
        );

        return $task;
    }

    /**
     * Deterministic owner hierarchy: designated operations owner (config) →
     * configured location manager → tenant admin → unassigned.
     */
    public function assign(Tenant $tenant, ReputationTask $task, ?User $actor = null): ?User
    {
        $owner = $this->designatedOwner($tenant);

        if ($owner === null) {
            $owner = $this->locationManager($tenant, $task->location_id);
        }

        if ($owner === null) {
            $owner = $this->tenantAdmin($tenant);
        }

        if ($owner !== null && $task->assigned_to_user_id !== $owner->id) {
            $task->update(['assigned_to_user_id' => $owner->id]);
            app(GreplioTrustRecordService::class)->record(
                $tenant,
                'internal_operational_task_creation',
                GreplioTrustEventType::ASSIGNED,
                $task->location_id,
                'business_issues',
                'reputation_task',
                (int) $task->id,
                $task->autonomy_correlation_id,
                $actor,
                $actor !== null ? GreplioTrustActorType::USER : GreplioTrustActorType::GREPLIO,
                null,
                'Deterministic owner assignment.',
            );
        }

        return $owner;
    }

    /**
     * Severity-based due date in the location timezone, skipping weekends.
     * These are Greplio operating defaults, not contractual SLAs.
     */
    public function dueDateFor(BusinessIssue $issue, ?Carbon $now = null): Carbon
    {
        $now = $now ?? now();
        $days = (int) config('services.greplio.operations.due_business_days.'.(string) $issue->severity, match ((string) $issue->severity) {
            'high' => 1,
            'medium' => 3,
            default => 7,
        });

        $timezone = $issue->location?->timezone ?: config('app.timezone', 'UTC');
        $local = $now->copy()->timezone($timezone)->startOfDay();
        $added = 0;

        while ($added < max(1, $days)) {
            $local = $local->addDay();
            if (! in_array($local->dayOfWeek, [Carbon::SATURDAY, Carbon::SUNDAY], true)) {
                $added++;
            }
        }

        return $local->setTime(17, 0, 0)->utc();
    }

    /**
     * Record completion. Completion NEVER resolves the issue; the issue moves
     * to MONITORING and waits for fresh review evidence.
     */
    public function complete(
        Tenant $tenant,
        ReputationTask $task,
        User $actor,
        string $completionNote,
        ?string $evidenceType = null,
        array $evidenceMetadata = [],
    ): ReputationTask {
        $task->update([
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => now(),
            'completed_by_user_id' => $actor->id,
            'completion_note' => $completionNote,
            'completion_evidence_type' => $evidenceType,
            'completion_evidence_metadata' => $evidenceMetadata === [] ? null : $evidenceMetadata,
        ]);

        $issue = $task->business_issue_id === null ? null : BusinessIssue::query()->find($task->business_issue_id);
        if ($issue !== null) {
            $issue->update([
                'action_status' => BusinessIssue::ACTION_COMPLETED,
                'status' => BusinessIssue::STATUS_MONITORING,
                'metadata' => array_merge(is_array($issue->metadata) ? $issue->metadata : [], [
                    'action_completed_at' => now()->toDateTimeString(),
                ]),
            ]);
        }

        app(GreplioTrustRecordService::class)->record(
            $tenant,
            'internal_operational_task_creation',
            GreplioTrustEventType::COMPLETED,
            $task->location_id,
            'business_issues',
            'reputation_task',
            (int) $task->id,
            $task->autonomy_correlation_id,
            $actor,
            GreplioTrustActorType::USER,
            null,
            'Operational action completed by human. Issue moved to monitoring.',
            null,
            null,
            null,
            [
                'evidence_type' => $evidenceType,
                'issue_id' => (int) $task->business_issue_id,
            ],
        );

        if ($issue !== null) {
            app(GreplioTrustRecordService::class)->record(
                $tenant,
                'internal_analysis',
                GreplioTrustEventType::MONITORING,
                $issue->location_id,
                'business_issues',
                'business_issue',
                (int) $issue->id,
                null,
                null,
                GreplioTrustActorType::GREPLIO,
                null,
                'Issue moved to monitoring; completion is not resolution.',
            );
        }

        return $task->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function operationsHealth(Tenant $tenant, array $locationIds, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('source', 'business_issue')
            ->get();

        return [
            'on_track' => $tasks->filter(fn (ReputationTask $task): bool => $task->status === ReputationTaskStatus::OPEN
                && $task->due_at !== null
                && $task->due_at->gt($now)
                && $task->assigned_to_user_id !== null)->count(),
            'needs_assignment' => $tasks->filter(fn (ReputationTask $task): bool => $task->assigned_to_user_id === null
                && in_array($task->status, [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE], true))->count(),
            'due_soon' => $tasks->filter(fn (ReputationTask $task): bool => $task->status === ReputationTaskStatus::OPEN
                && $task->due_at !== null
                && $task->due_at->gt($now)
                && $task->due_at->lte($now->copy()->addDay()))->count(),
            'overdue' => $tasks->filter(fn (ReputationTask $task): bool => $task->status === ReputationTaskStatus::OVERDUE)->count(),
            'blocked' => 0,
            'monitoring_outcome' => BusinessIssue::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', [BusinessIssue::STATUS_MONITORING, BusinessIssue::STATUS_IMPROVING])
                ->count(),
        ];
    }

    private function designatedOwner(Tenant $tenant): ?User
    {
        if ($tenant->operations_default_owner_user_id !== null) {
            return User::query()->whereKey((int) $tenant->operations_default_owner_user_id)->first();
        }

        $userId = (int) config('services.greplio.operations.default_owner_user_id', 0);

        return $userId > 0 ? User::query()->whereKey($userId)->first() : null;
    }

    private function locationManager(Tenant $tenant, ?int $locationId): ?User
    {
        if ($locationId === null) {
            return null;
        }

        $assignment = LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('assignment_role', LocationUserAssignment::ROLE_LOCATION_MANAGER)
            ->first();

        return $assignment?->user;
    }

    private function tenantAdmin(Tenant $tenant): ?User
    {
        $admin = User::query()
            ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
            ->get()
            ->first(fn (User $user): bool => app(TenantPermissionService::class)->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            ));

        return $admin;
    }
}
