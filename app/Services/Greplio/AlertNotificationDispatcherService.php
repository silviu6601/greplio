<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\StaffWorkingSchedule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Demo\GreplioDemoGuardService;
use App\Services\Greplio\Notifications\GreplioNotificationDeliveryService;
use App\Services\Greplio\Notifications\GreplioNotificationRoutingService;
use App\Services\Greplio\Tasks\ReputationTaskEscalationService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Collection;

class AlertNotificationDispatcherService
{
    public function __construct(
        private AlertNotificationPreferenceService $preferenceService,
        private GreplioNotificationRoutingService $routingService,
        private ReputationTaskEscalationService $taskEscalationService,
        private GreplioNotificationDeliveryService $deliveryService,
        private LocationAccessService $locationAccessService,
        private TenantPermissionService $tenantPermissionService,
    ) {}

    /**
     * @return array<int, AlertNotificationDelivery>
     */
    public function dispatchAlert(GreplioAlert $alert, ?User $user = null, bool $recordSkipped = false): array
    {
        $alert->loadMissing('tenant', 'location');
        $deliveries = [];

        if ($user === null && $alert->location !== null) {
            $recipients = $this->recipientsForAlert($alert);

            if ($recipients->isNotEmpty()) {
                foreach ($recipients as $recipient) {
                    array_push($deliveries, ...$this->dispatchAlert($alert, $recipient, $recordSkipped));
                }

                return $deliveries;
            }
        }

        // Defense-in-depth: when a specific user is provided, verify they can
        // receive notifications for the alert's location (if location-scoped).
        if ($user !== null && ! $this->userCanReceiveAlert($user, $alert)) {
            return [];
        }

        // Schedule enforcement: skip non-admin users outside their working hours
        if ($user !== null && ! $this->userIsWithinNotificationSchedule($user, $alert)) {
            return [];
        }

        foreach (AlertNotificationChannel::CHANNELS as $channel) {
            $delivery = $this->dispatchAlertToChannel($alert->tenant, $alert, $channel, $user, $recordSkipped);

            if ($delivery !== null) {
                $deliveries[] = $delivery;
            }
        }

        return $deliveries;
    }

    private function recipientsForAlert(GreplioAlert $alert): Collection
    {
        if ($alert->alert_type === GreplioAlertType::TASK_OVERDUE && $alert->reputation_task_id !== null) {
            $alert->loadMissing('reputationTask');

            if ($alert->reputationTask !== null) {
                return $this->taskEscalationService->recipientsForOverdueTask($alert->reputationTask);
            }
        }

        return $this->routingService->recipientsForLocation($alert->tenant, $alert->location, $alert->alert_type, [
            'severity' => $alert->severity,
        ]);
    }

    public function dispatchAlertToChannel(Tenant $tenant, GreplioAlert $alert, string $channel, ?User $user = null, bool $recordSkipped = false): ?AlertNotificationDelivery
    {
        if ($alert->tenant_id !== $tenant->id) {
            throw new \InvalidArgumentException('Alert must belong to the tenant.');
        }

        if (in_array($channel, AlertNotificationChannel::EXTERNAL_CHANNELS, true)) {
            app(GreplioDemoGuardService::class)
                ->assertNotDemo($tenant, 'external notification');
        }

        $preference = $this->preferenceService->effectivePreference($tenant, $user, $channel, $alert->alert_type);

        if ($channel === AlertNotificationChannel::EMAIL) {
            return $this->deliveryService->deliverEmail($tenant, $alert, $user, $preference);
        }

        if ($channel === AlertNotificationChannel::SMS) {
            return $this->deliveryService->deliverSms($tenant, $alert, $user, $preference);
        }

        if ($channel === AlertNotificationChannel::SLACK) {
            return $this->deliveryService->deliverSlack($tenant, $alert, $user, $preference);
        }

        if ($channel === AlertNotificationChannel::TEAMS) {
            return $this->deliveryService->deliverTeams($tenant, $alert, $user, $preference);
        }

        if (! $preference->enabled) {
            if (! $recordSkipped) {
                return null;
            }

            return $this->createDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::SKIPPED, $preference->destination, [
                'reason' => 'channel_disabled',
            ]);
        }

        if ($channel === AlertNotificationChannel::IN_APP) {
            return $this->createDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::SENT, $preference->destination, [
                'driver' => 'in_app',
                'sent_without_external_provider' => true,
            ], sentAt: now());
        }

        return $this->createDelivery($alert, $user, $channel, AlertNotificationDeliveryStatus::PENDING, $preference->destination, [
            'driver' => 'null',
            'external_delivery_disabled' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function createDelivery(GreplioAlert $alert, ?User $user, string $channel, string $status, ?string $destination, array $metadata = [], mixed $sentAt = null): AlertNotificationDelivery
    {
        return AlertNotificationDelivery::query()->create([
            'tenant_id' => $alert->tenant_id,
            'user_id' => $user?->id,
            'greplio_alert_id' => $alert->id,
            'channel' => $channel,
            'status' => $status,
            'destination_snapshot' => $this->preferenceService->redactDestination($destination),
            'error_message' => null,
            'metadata' => $this->preferenceService->redactMetadata(array_merge($this->alertMetadata($alert), $metadata)),
            'sent_at' => $sentAt,
        ]);
    }

    public function failedDelivery(GreplioAlert $alert, ?User $user, string $channel, string $errorMessage, ?string $destination = null): AlertNotificationDelivery
    {
        return AlertNotificationDelivery::query()->create([
            'tenant_id' => $alert->tenant_id,
            'user_id' => $user?->id,
            'greplio_alert_id' => $alert->id,
            'channel' => $channel,
            'status' => AlertNotificationDeliveryStatus::FAILED,
            'destination_snapshot' => $this->preferenceService->redactDestination($destination),
            'error_message' => $this->redactErrorMessage($errorMessage, $destination),
            'metadata' => array_merge($this->alertMetadata($alert), [
                'driver' => 'null',
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function alertMetadata(GreplioAlert $alert): array
    {
        return [
            'alert_type' => $alert->alert_type,
            'alert_title' => $alert->title,
            'location_id' => $alert->location_id,
            'review_id' => $alert->review_id,
        ];
    }

    private function redactErrorMessage(string $errorMessage, ?string $destination = null): string
    {
        if ($destination !== null && $destination !== '') {
            $errorMessage = str_replace($destination, '[redacted]', $errorMessage);
        }

        foreach (config('services', []) as $serviceConfig) {
            if (! is_array($serviceConfig)) {
                continue;
            }

            foreach ($serviceConfig as $key => $value) {
                if (is_string($value) && filled($value) && str((string) $key)->contains(['key', 'secret', 'token', 'password'])) {
                    $errorMessage = str_replace($value, '[redacted]', $errorMessage);
                }
            }
        }

        return $errorMessage;
    }

    /**
     * Check whether a specific user should receive a location-scoped alert.
     * Admins and users with VIEW_ALL_LOCATIONS can receive all alerts.
     * Non-admin users can only receive alerts for locations they are assigned to.
     * Alerts with no location are delivered to all valid tenant users (existing behavior).
     */
    private function userCanReceiveAlert(User $user, GreplioAlert $alert): bool
    {
        $tenant = $alert->tenant;

        if ($tenant === null) {
            return false;
        }

        // Blocked users never receive alerts
        if ($user->is_blocked) {
            return false;
        }

        // User must belong to the alert's tenant
        if (! $user->tenants()->where('tenant_id', $tenant->id)->exists()) {
            return false;
        }

        // Admins and all-location users can receive any tenant alert
        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->tenantPermissionService->getTenantUserRoles($tenant, $user), true)) {
            return true;
        }

        if ($this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS)) {
            return true;
        }

        // Non-admin users: check location access
        // Resolve location: prefer alert's direct location, fall back to task's location
        $alert->loadMissing('location', 'reputationTask.location');

        $alertLocationId = $alert->location_id;
        $taskLocationId = $alert->reputationTask?->location_id;

        // If both exist and conflict, do not deliver
        if ($alertLocationId !== null && $taskLocationId !== null && $alertLocationId !== $taskLocationId) {
            return false;
        }

        $effectiveLocationId = $alertLocationId ?? $taskLocationId;

        // Alerts with no location: deliver to all valid tenant users (existing behavior)
        if ($effectiveLocationId === null) {
            return true;
        }

        return $this->locationAccessService->canAccessLocation($user, $tenant, $effectiveLocationId);
    }

    /**
     * Check whether the user is within their working schedule for this alert.
     * Admins and all-location users bypass schedule checks.
     * Staff without a schedule, or with a disabled schedule, are not restricted.
     * Only applies to location-scoped alerts; tenant-wide alerts bypass schedule.
     */
    private function userIsWithinNotificationSchedule(User $user, GreplioAlert $alert): bool
    {
        $tenant = $alert->tenant;

        if ($tenant === null || $user->is_blocked) {
            return false;
        }

        // Admins and all-location users are not restricted by schedule
        if (in_array(TenancyPermissionConstants::ROLE_ADMIN, $this->tenantPermissionService->getTenantUserRoles($tenant, $user), true)) {
            return true;
        }

        if ($this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS)) {
            return true;
        }

        // Only apply schedule to location-scoped alerts
        $alert->loadMissing('location', 'reputationTask.location');

        $alertLocationId = $alert->location_id;
        $taskLocationId = $alert->reputationTask?->location_id;

        $effectiveLocationId = $alertLocationId ?? $taskLocationId;

        if ($effectiveLocationId === null) {
            return true; // Tenant-wide alert — no schedule restriction
        }

        // Look up the user's schedule
        $schedule = StaffWorkingSchedule::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->first();

        if ($schedule === null || ! $schedule->enabled) {
            return true; // No schedule or disabled — no restriction
        }

        // Resolve timezone: schedule > alert location > app default
        if ($schedule->timezone === null && $alert->location?->timezone !== null) {
            $schedule->timezone = $alert->location->timezone;
        }

        return $schedule->isWithinWorkingHours(now());
    }
}
