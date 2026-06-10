<?php

namespace App\Services\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationDeliveryService;
use App\Services\Greplio\Notifications\GreplioNotificationRoutingService;
use App\Services\Greplio\Tasks\ReputationTaskEscalationService;
use Illuminate\Support\Collection;

class AlertNotificationDispatcherService
{
    public function __construct(
        private AlertNotificationPreferenceService $preferenceService,
        private GreplioNotificationRoutingService $routingService,
        private ReputationTaskEscalationService $taskEscalationService,
        private GreplioNotificationDeliveryService $deliveryService,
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
}
