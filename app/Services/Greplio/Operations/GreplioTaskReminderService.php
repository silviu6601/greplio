<?php

namespace App\Services\Greplio\Operations;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\ReputationTaskStatus;
use App\Models\ReputationTask;
use App\Models\Tenant;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\Tasks\ReputationTaskEscalationService;
use Illuminate\Support\Carbon;

/**
 * Step 11A — bounded task reminders (due soon / due today / overdue) and
 * escalation with Trust Record events. Notification failures never corrupt
 * task status.
 */
class GreplioTaskReminderService
{
    public function __construct(
        private readonly ReputationTaskEscalationService $escalation,
        private readonly GreplioAlertService $alerts,
        private readonly AlertNotificationDispatcherService $dispatcher,
        private readonly GreplioTrustRecordService $trust,
    ) {}

    /**
     * @return array<string, int>
     */
    public function process(?Carbon $now = null, ?Tenant $tenant = null): array
    {
        $now = $now ?? now();
        $cooldownHours = (int) config('services.greplio.operations.reminder_cooldown_hours', 24);
        $dueSoonHours = (int) config('services.greplio.operations.due_soon_hours', 24);
        $stats = ['due_soon' => 0, 'due_today' => 0, 'overdue' => 0, 'escalated' => 0, 'skipped' => 0];

        ReputationTask::query()
            ->with(['tenant', 'location', 'assignedToUser'])
            ->when($tenant !== null, fn ($query) => $query->where('tenant_id', $tenant->id))
            ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
            ->whereNotNull('due_at')
            ->orderBy('id')
            ->each(function (ReputationTask $task) use (&$stats, $now, $cooldownHours, $dueSoonHours): void {
                if ($this->escalation->recentlyReminded($task, $cooldownHours)) {
                    $stats['skipped']++;

                    return;
                }

                $due = Carbon::parse($task->due_at);

                if ($due->lt($now)) {
                    if ($task->status !== ReputationTaskStatus::OVERDUE) {
                        $task->update(['status' => ReputationTaskStatus::OVERDUE]);
                        $this->trust->record(
                            $task->tenant,
                            'internal_operational_task_creation',
                            GreplioTrustEventType::OVERDUE,
                            $task->location_id,
                            'business_issues',
                            'reputation_task',
                            (int) $task->id,
                            $task->autonomy_correlation_id,
                            null,
                            GreplioTrustActorType::SYSTEM,
                            null,
                            'Task became overdue.',
                        );
                    }

                    $stats['overdue']++;

                    if (! (bool) ($task->metadata['escalated'] ?? false) && $this->escalation->shouldEscalate($task->refresh())) {
                        $this->escalation->markEscalated($task, ['escalation_reason' => 'overdue_task_reminder']);
                        $this->trust->record(
                            $task->tenant,
                            'internal_operational_task_creation',
                            GreplioTrustEventType::ESCALATED,
                            $task->location_id,
                            'business_issues',
                            'reputation_task',
                            (int) $task->id,
                            $task->autonomy_correlation_id,
                            null,
                            GreplioTrustActorType::SYSTEM,
                            null,
                            'Overdue task escalated.',
                        );
                        $stats['escalated']++;
                    }
                } elseif ($due->lte($now->copy()->endOfDay())) {
                    $stats['due_today']++;
                } elseif ($due->lte($now->copy()->addHours($dueSoonHours))) {
                    $stats['due_soon']++;
                } else {
                    $stats['skipped']++;

                    return;
                }

                $this->dispatchReminder($task);
            });

        return $stats;
    }

    private function dispatchReminder(ReputationTask $task): void
    {
        try {
            $alert = $this->alerts->generateAlertFromReputationTask($task->refresh());
            if ($alert !== null) {
                $this->dispatcher->dispatchAlert($alert);
            }
            $this->escalation->markReminded($task);
        } catch (\Throwable) {
            // Notification failure must not corrupt task status.
        }
    }
}
