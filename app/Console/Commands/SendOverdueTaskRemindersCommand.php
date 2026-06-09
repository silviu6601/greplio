<?php

namespace App\Console\Commands;

use App\Constants\ReputationTaskStatus;
use App\Models\ReputationTask;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\Tasks\ReputationTaskEscalationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:send-overdue-task-reminders {--cooldown-hours=24 : Skip tasks reminded within this many hours}')]
#[Description('Send Greplio overdue reputation task reminders using location assignment routing.')]
class SendOverdueTaskRemindersCommand extends Command
{
    public function handle(ReputationTaskEscalationService $escalationService, GreplioAlertService $alertService, AlertNotificationDispatcherService $dispatcher): int
    {
        $sent = 0;
        $skipped = 0;

        ReputationTask::query()
            ->with(['tenant', 'location', 'assignedToUser'])
            ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->orderBy('id')
            ->each(function (ReputationTask $task) use ($escalationService, $alertService, &$sent, &$skipped): void {
                if ($escalationService->recentlyReminded($task, (int) $this->option('cooldown-hours'))) {
                    $skipped++;

                    return;
                }

                if ($task->status !== ReputationTaskStatus::OVERDUE) {
                    $task->update(['status' => ReputationTaskStatus::OVERDUE]);
                    $task->refresh();
                }

                $recipients = $escalationService->recipientsForOverdueTask($task);

                if ($recipients->isEmpty()) {
                    $skipped++;

                    return;
                }

                if ($escalationService->shouldEscalate($task)) {
                    $task = $escalationService->markEscalated($task, [
                        'escalation_reason' => 'overdue_task_reminder',
                    ]);
                }

                $alert = $alertService->generateAlertFromReputationTask($task);

                if ($alert !== null && ! $alert->wasRecentlyCreated) {
                    $dispatcher->dispatchAlert($alert);
                }

                $escalationService->markReminded($task);
                $sent++;
            });

        $this->info(sprintf('Sent %d overdue task reminders. Skipped %d tasks.', $sent, $skipped));

        return self::SUCCESS;
    }
}
