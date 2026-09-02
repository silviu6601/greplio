<?php

namespace App\Jobs\Greplio;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioNotification;
use App\Dto\GreplioNotificationEvent;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioNtfySubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationCoreService;
use App\Services\Greplio\Ntfy\GreplioNtfyPublisher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GreplioNtfyNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(GreplioNtfyPublisher $publisher, GreplioNotificationCoreService $core): void
    {
        $delivery = AlertNotificationDelivery::query()->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        $tenant = Tenant::query()->find($delivery->tenant_id);
        $user = User::query()->find($delivery->user_id);
        $subscription = GreplioNtfySubscription::query()
            ->where('user_id', $delivery->user_id)
            ->active()
            ->latest('id')
            ->first();

        if ($tenant === null || $user === null || $subscription === null) {
            $delivery->update([
                'status' => AlertNotificationDeliveryStatus::SKIPPED,
                'error_message' => 'No active mobile app connection.',
            ]);

            return;
        }

        $meta = $delivery->metadata ?? [];
        $event = new GreplioNotificationEvent(
            eventType: (string) ($meta['event_type'] ?? 'ntfy'),
            category: (string) ($meta['category'] ?? GreplioNotification::CATEGORY_SYSTEM_ACCOUNT),
            severity: (string) ($meta['severity'] ?? GreplioNotification::SEVERITY_NORMAL),
            tenantId: (int) $tenant->id,
            locationId: isset($meta['location_id']) ? (int) $meta['location_id'] : null,
            title: (string) ($meta['title'] ?? 'Greplio'),
            message: (string) ($meta['message'] ?? ''),
            actionUrl: isset($meta['action_url']) ? (string) $meta['action_url'] : null,
            dedupeKey: (string) ($meta['dedupe_key'] ?? ''),
            occurredAt: now(),
        );

        $isTest = (string) ($meta['is_test'] ?? '') === '1';
        if (! $core->authorizedFor($tenant, $user, $event)
            || (! $isTest && ! $core->ntfyAllowed($tenant, $user, $event->category))) {
            $delivery->update([
                'status' => AlertNotificationDeliveryStatus::SKIPPED,
                'error_message' => 'Mobile app notifications are disabled for this event.',
            ]);

            return;
        }

        $result = $publisher->publish($subscription, $user, [
            'title' => (string) ($meta['title'] ?? 'Greplio'),
            'message' => (string) ($meta['message'] ?? ''),
            'action_url' => isset($meta['action_url']) ? (string) $meta['action_url'] : null,
            'priority' => $this->priority($event->severity),
            'is_test' => $isTest,
        ]);

        if ($result['accepted']) {
            $subscription->update(['last_success_at' => now()]);
            $delivery->update([
                'status' => AlertNotificationDeliveryStatus::SENT,
                'sent_at' => now(),
                'error_message' => null,
                'metadata' => [...$meta, 'failure_category' => null, 'channel' => AlertNotificationChannel::NTFY],
            ]);

            return;
        }

        $failure = (string) ($result['failure'] ?? GreplioNotification::FAILURE_PERMANENT);
        $retryCount = (int) ($meta['retry_count'] ?? 0);

        if ($failure === GreplioNotification::FAILURE_NTFY_UNAVAILABLE && $retryCount < 2) {
            $delivery->update([
                'metadata' => [...$meta, 'retry_count' => $retryCount + 1],
                'error_message' => 'Mobile app service temporarily unavailable.',
            ]);
            $this->release((int) config('services.greplio.ntfy.retry_seconds', 60));

            return;
        }

        $delivery->update([
            'status' => AlertNotificationDeliveryStatus::FAILED,
            'sent_at' => $delivery->sent_at,
            'error_message' => $this->customerFailure($failure),
            'metadata' => [...$meta, 'failure_category' => $failure, 'channel' => AlertNotificationChannel::NTFY],
        ]);
    }

    private function priority(string $severity): int
    {
        return match ($severity) {
            GreplioNotification::SEVERITY_CRITICAL => 5,
            GreplioNotification::SEVERITY_IMPORTANT => 4,
            GreplioNotification::SEVERITY_INFORMATIONAL => 2,
            default => 3,
        };
    }

    private function customerFailure(string $failure): string
    {
        return match ($failure) {
            GreplioNotification::FAILURE_MOBILE_NOT_CONNECTED => 'Mobile app connection is not active.',
            GreplioNotification::FAILURE_NTFY_UNAVAILABLE => 'Mobile app service is temporarily unavailable.',
            GreplioNotification::FAILURE_NTFY_AUTH => 'Mobile app service authentication failed.',
            GreplioNotification::FAILURE_NTFY_TOPIC_ACCESS => 'Mobile app topic access failed.',
            default => 'Mobile app delivery failed.',
        };
    }
}
