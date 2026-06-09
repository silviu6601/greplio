<?php

namespace App\Services\Greplio\Tasks;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Models\ReputationTask;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Notifications\GreplioNotificationRoutingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReputationTaskEscalationService
{
    public function __construct(
        private GreplioNotificationRoutingService $routingService,
        private LocationAccessService $locationAccessService,
        private AlertNotificationPreferenceService $preferenceService,
    ) {}

    /**
     * @return Collection<int, User>
     */
    public function recipientsForAssignedTask(ReputationTask $task): Collection
    {
        $task->loadMissing('tenant', 'location', 'assignedToUser');

        if ($task->assignedToUser === null || ! $this->canReceiveTaskNotification($task, $task->assignedToUser)) {
            return collect();
        }

        return collect([$task->assignedToUser])->values();
    }

    /**
     * @return Collection<int, User>
     */
    public function recipientsForOverdueTask(ReputationTask $task): Collection
    {
        $task->loadMissing('tenant', 'location');

        $recipients = $this->recipientsForAssignedTask($task)
            ->merge($this->routingService->recipientsForLocation($task->tenant, $task->location, GreplioAlertType::TASK_OVERDUE));

        if ($this->shouldEscalate($task)) {
            $recipients = $recipients->merge($this->routingService->recipientsForLocation($task->tenant, $task->location, GreplioAlertType::TASK_OVERDUE, [
                'severity' => GreplioAlertSeverity::CRITICAL,
            ]));
        }

        return $recipients
            ->unique('id')
            ->values();
    }

    public function shouldEscalate(ReputationTask $task): bool
    {
        $priority = strtolower((string) ($task->metadata['priority'] ?? 'normal'));

        if (in_array($priority, ['high', 'critical'], true)) {
            return true;
        }

        if ($task->due_at === null) {
            return false;
        }

        return $task->due_at->lte(now()->subHours((int) config('greplio.task_escalation.overdue_hours', 48)));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function markEscalated(ReputationTask $task, array $metadata = []): ReputationTask
    {
        $existingMetadata = $task->metadata ?? [];

        $task->forceFill([
            'metadata' => array_merge($existingMetadata, $metadata, [
                'escalated' => true,
                'escalated_at' => $existingMetadata['escalated_at'] ?? now()->toISOString(),
                'escalation_level' => max(1, (int) ($existingMetadata['escalation_level'] ?? 0) + 1),
            ]),
        ])->save();

        return $task->refresh();
    }

    public function recentlyReminded(ReputationTask $task, int $cooldownHours = 24): bool
    {
        $lastRemindedAt = $task->metadata['last_reminded_at'] ?? null;

        return is_string($lastRemindedAt)
            && Carbon::parse($lastRemindedAt)->gt(now()->subHours($cooldownHours));
    }

    public function markReminded(ReputationTask $task): ReputationTask
    {
        $metadata = $task->metadata ?? [];
        $metadata['last_reminded_at'] = now()->toISOString();

        $task->forceFill(['metadata' => $metadata])->save();

        return $task->refresh();
    }

    private function canReceiveTaskNotification(ReputationTask $task, User $user): bool
    {
        return ! $user->is_blocked
            && $user->tenants()->where('tenant_id', $task->tenant_id)->exists()
            && $this->locationAccessService->canAccessLocation($user, $task->tenant, $task->location)
            && $this->preferenceService->effectivePreference($task->tenant, $user, AlertNotificationChannel::IN_APP, GreplioAlertType::TASK_OVERDUE)->enabled;
    }
}
