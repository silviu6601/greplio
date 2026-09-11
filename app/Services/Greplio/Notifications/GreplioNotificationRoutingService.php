<?php

namespace App\Services\Greplio\Notifications;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GreplioNotificationRoutingService
{
    public function __construct(
        private AlertNotificationPreferenceService $preferenceService,
        private TenantPermissionService $tenantPermissionService,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return Collection<int, User>
     */
    public function recipientsForLocation(Tenant $tenant, Location $location, string $eventType, array $options = []): Collection
    {
        if ((int) $location->tenant_id !== (int) $tenant->id) {
            return collect();
        }

        $recipients = collect()
            ->merge($this->directAssignedUsers($tenant, $location, $eventType))
            ->merge($this->teamAssignedUsers($tenant, $location, $eventType));

        if ($this->shouldIncludeHqUsers($eventType, $options)) {
            $recipients = $recipients->merge($this->hqUsers($tenant));
        }

        return $this->filterRecipients($tenant, $recipients, $eventType);
    }

    /**
     * @return Collection<int, User>
     */
    public function recipientsForTask(ReputationTask $task): Collection
    {
        $task->loadMissing('tenant', 'location', 'assignedToUser');

        if ($task->assignedToUser !== null && $this->validTenantUser($task->tenant, $task->assignedToUser)) {
            $recipients = collect([$task->assignedToUser]);

            if ($task->status === ReputationTaskStatus::OVERDUE && (bool) ($task->metadata['escalated'] ?? false)) {
                $recipients = $recipients->merge($this->hqUsers($task->tenant));
            }

            return $this->filterRecipients($task->tenant, $recipients, GreplioAlertType::TASK_OVERDUE);
        }

        $recipients = $this->recipientsForLocation($task->tenant, $task->location, GreplioAlertType::TASK_ASSIGNED);

        if ($recipients->isEmpty()) {
            return $this->filterRecipients($task->tenant, $this->hqUsers($task->tenant), GreplioAlertType::TASK_ASSIGNED);
        }

        return $recipients;
    }

    /**
     * @return Collection<int, User>
     */
    public function recipientsForRiskAlert(ReviewRiskAlert|GreplioAlert $alert): Collection
    {
        $alert->loadMissing('tenant', 'location');

        return $this->recipientsForLocation($alert->tenant, $alert->location, GreplioAlertType::RISKY_REVIEW_DETECTED, [
            'severity' => $alert->severity,
            'risk_level' => $alert->risk_level ?? null,
        ]);
    }

    /**
     * @return Collection<int, User>
     */
    public function recipientsForReview(Review $review, string $eventType): Collection
    {
        $review->loadMissing('tenant', 'location');

        return $this->recipientsForLocation($review->tenant, $review->location, $eventType, [
            'rating' => $review->rating,
            'severity' => (int) $review->rating <= 2 ? GreplioAlertSeverity::WARNING : GreplioAlertSeverity::INFO,
        ]);
    }

    public function userWantsEvent(User $user, Tenant $tenant, string $eventType, string $channel): bool
    {
        if (! $this->validTenantUser($tenant, $user)) {
            return false;
        }

        $alertType = $this->preferenceAlertType($eventType);

        if (! in_array($alertType, GreplioAlertType::TYPES, true)) {
            return true;
        }

        return $this->preferenceService->effectivePreference($tenant, $user, $channel, $alertType)->enabled;
    }

    /**
     * @return Collection<int, User>
     */
    private function directAssignedUsers(Tenant $tenant, Location $location, string $eventType): Collection
    {
        return $location->userAssignments()
            ->where('tenant_id', $tenant->id)
            ->where($this->assignmentFlag($eventType), true)
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter();
    }

    /**
     * @return Collection<int, User>
     */
    private function teamAssignedUsers(Tenant $tenant, Location $location, string $eventType): Collection
    {
        if (! config('app.teams_enabled', false)) {
            return collect();
        }

        $teamIds = $location->teamAssignments()
            ->where('tenant_id', $tenant->id)
            ->where($this->assignmentFlag($eventType), true)
            ->pluck('team_id');

        if ($teamIds->isEmpty()) {
            return collect();
        }

        $userIds = DB::table('team_tenant_user')
            ->join('tenant_user', 'tenant_user.id', '=', 'team_tenant_user.tenant_user_id')
            ->where('tenant_user.tenant_id', $tenant->id)
            ->whereIn('team_tenant_user.team_id', $teamIds)
            ->pluck('tenant_user.user_id');

        return User::query()
            ->whereIn('id', $userIds)
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    private function hqUsers(Tenant $tenant): Collection
    {
        return $tenant->users()
            ->where('is_blocked', false)
            ->get()
            ->filter(fn (User $user): bool => $this->tenantPermissionService->tenantUserHasPermissionTo(
                $tenant,
                $user,
                TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            ) || in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->tenantPermissionService->getTenantUserRoles($tenant, $user), true))
            ->values();
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @return Collection<int, User>
     */
    private function filterRecipients(Tenant $tenant, Collection $recipients, string $eventType): Collection
    {
        return $recipients
            ->filter(fn (?User $user): bool => $user instanceof User)
            ->unique('id')
            ->filter(fn (User $user): bool => $this->validTenantUser($tenant, $user))
            ->filter(fn (User $user): bool => $this->userWantsEvent($user, $tenant, $eventType, AlertNotificationChannel::IN_APP))
            ->values();
    }

    private function validTenantUser(Tenant $tenant, User $user): bool
    {
        return ! $user->is_blocked
            && $user->tenants()
                ->where('tenant_id', $tenant->id)
                ->exists();
    }

    private function assignmentFlag(string $eventType): string
    {
        if ($eventType === GreplioAlertType::TASK_ASSIGNED || $eventType === GreplioAlertType::TASK_OVERDUE || $eventType === GreplioAlertType::TASK_ESCALATED) {
            return 'receives_tasks';
        }

        if (in_array($eventType, [GreplioAlertType::WEEKLY_REPORT, GreplioAlertType::MONTHLY_REPORT, 'hq_report'], true)) {
            return 'receives_reports';
        }

        return 'receives_alerts';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function shouldIncludeHqUsers(string $eventType, array $options): bool
    {
        if (in_array($eventType, [
            GreplioAlertType::WEEKLY_REPORT,
            GreplioAlertType::MONTHLY_REPORT,
            'hq_report',
            GreplioAlertType::RISKY_REVIEW_DETECTED,
            GreplioAlertType::REVIEW_SYNC_FAILED,
            GreplioAlertType::BUSINESS_PROFILE_SYNC_FAILED,
            GreplioAlertType::LOCATION_SCORE_HIGH_RISK,
        ], true)) {
            return true;
        }

        return in_array($options['severity'] ?? null, [
            GreplioAlertSeverity::CRITICAL,
            'critical',
            'high',
        ], true);
    }

    private function preferenceAlertType(string $eventType): string
    {
        return match ($eventType) {
            'hq_report', GreplioAlertType::MONTHLY_REPORT => GreplioAlertType::WEEKLY_REPORT,
            default => $eventType,
        };
    }
}
