<?php

namespace App\Jobs\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Dto\GreplioNotificationEvent;
use App\Mail\Greplio\UserNotificationMail;
use App\Models\AlertNotificationDelivery;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Throwable;

class GreplioEmailNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $userId,
        public readonly int $deliveryId,
    ) {}

    public function handle(GreplioNotificationCoreService $core): void
    {
        $delivery = AlertNotificationDelivery::query()->find($this->deliveryId);
        $tenant = Tenant::query()->find($this->tenantId);
        $user = User::query()->find($this->userId);
        if ($delivery === null || $tenant === null || $user === null) {
            return;
        }

        $metadata = $delivery->metadata ?? [];
        $event = new GreplioNotificationEvent(
            eventType: (string) ($metadata['event_type'] ?? 'unknown'),
            category: (string) ($metadata['category'] ?? GreplioNotification::CATEGORY_SYSTEM_ACCOUNT),
            severity: (string) ($metadata['severity'] ?? GreplioNotification::SEVERITY_NORMAL),
            tenantId: $this->tenantId,
            locationId: isset($metadata['location_id']) ? (int) $metadata['location_id'] : null,
            title: (string) ($metadata['title'] ?? $delivery->alert?->title ?? 'Greplio notification'),
            message: (string) ($metadata['message'] ?? ''),
            actionUrl: isset($metadata['action_url']) ? (string) $metadata['action_url'] : null,
            dedupeKey: (string) ($metadata['dedupe_key'] ?? $delivery->id),
            occurredAt: now(),
            metadata: $metadata,
        );

        if (! $core->authorizedFor($tenant, $user, $event)) {
            $this->mark($delivery, AlertNotificationDeliveryStatus::SKIPPED, GreplioNotification::FAILURE_RECIPIENT_NOT_AUTHORIZED);

            return;
        }

        if (blank($user->email)) {
            $this->mark($delivery, AlertNotificationDeliveryStatus::SKIPPED, GreplioNotification::FAILURE_NO_DESTINATION);

            return;
        }

        try {
            Mail::to($user->email)->send(new UserNotificationMail($event->title, $event->message, $event->actionUrl));
            $this->mark($delivery, AlertNotificationDeliveryStatus::SENT, null);
        } catch (Throwable $exception) {
            $retry = (int) ($metadata['retry_count'] ?? 0);
            if ($retry < 2) {
                $delivery->update([
                    'metadata' => [...$metadata, 'retry_count' => $retry + 1],
                    'error_message' => 'Email transport temporary failure.',
                ]);
                $this->release(60);

                return;
            }
            $this->mark($delivery, AlertNotificationDeliveryStatus::FAILED, GreplioNotification::FAILURE_TEMPORARY, 'Email transport failure.');
        }
    }

    private function mark(AlertNotificationDelivery $delivery, string $status, ?string $failureCategory, ?string $error = null): void
    {
        $metadata = $delivery->metadata ?? [];
        $delivery->update([
            'status' => $status,
            'error_message' => $error,
            'sent_at' => $status === AlertNotificationDeliveryStatus::SENT ? now() : $delivery->sent_at,
            'metadata' => [...$metadata, 'failure_category' => $failureCategory, 'channel' => AlertNotificationChannel::EMAIL],
        ]);
    }
}
